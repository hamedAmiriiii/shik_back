<?php

namespace App\Services\Moadian;

use App\Support\OutboundHttp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Morilog\Jalali\Jalalian;
use RuntimeException;
use ZipArchive;

/**
 * استعلام شناسهٔ ۱۳ رقمی از فهرست مهمان سامانهٔ رسمی stuffid.tax.gov.ir.
 * پاسخ جستجو فقط نام فایل است؛ عنوان و نرخ از همان فایل خوانده می‌شود.
 */
class MoadianStuffCatalog
{
    private const GRAPHQL = 'https://stuffid.tax.gov.ir/portal-gateway/StuffRate/gs/graphql';

    private const DOWNLOAD = 'https://stuffid.tax.gov.ir/portal-gateway/upload/gs/api/v1/exportguest/download/';

    private const QUERY = <<<'GQL'
query getInfoByGuids($input: GetInformationWithIDFilterServiceInputDto32973QueryInput) {
  GetInformationWithIDFilter(input: $input) {
    data { fileName }
    message
    statusCode
  }
}
GQL;

    /**
     * @return array{sstid: string, title: string, vat_rate: float, taxable: string|null, type: string|null, expiration_date: string|null, expired: bool}
     */
    public function lookup(string $sstid): array
    {
        $sstid = self::digits($sstid);
        if (! preg_match('/^\d{13}$/', $sstid)) {
            throw new RuntimeException('شناسه کالا/خدمت باید ۱۳ رقم باشد.');
        }

        $cacheKey = 'moadian.stuff.catalog.v1.'.$sstid;
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && ($cached['sstid'] ?? null) === $sstid) {
            return $cached;
        }
        if ($cached === 'missing') {
            throw new RuntimeException('این شناسه در فهرست رسمی سازمان امور مالیاتی پیدا نشد.');
        }

        $row = $this->fetch($sstid);
        if ($row === null) {
            Cache::put($cacheKey, 'missing', now()->addMinutes(15));
            throw new RuntimeException('این شناسه در فهرست رسمی سازمان امور مالیاتی پیدا نشد.');
        }

        Cache::put($cacheKey, $row, now()->addDay());

        return $row;
    }

    public static function digits(string $value): string
    {
        $map = [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ];

        return preg_replace('/\D+/', '', strtr(trim($value), $map)) ?? '';
    }

    /**
     * @return array{sstid: string, title: string, vat_rate: float, taxable: string|null, type: string|null, expiration_date: string|null, expired: bool}|null
     */
    private function fetch(string $sstid): ?array
    {
        foreach ([0, 1] as $exportType) {
            $fileName = $this->requestFile($sstid, $exportType);
            if ($fileName === null) {
                continue;
            }
            $row = $this->readExport($fileName, $sstid);
            if ($row !== null) {
                return $row;
            }
        }

        return null;
    }

    private function requestFile(string $sstid, int $exportType): ?string
    {
        $timeout = max(10, (int) config('services.moadian.stuff_lookup_timeout', 25));
        try {
            $response = Http::withOptions(OutboundHttp::sslOptions())
                ->timeout($timeout)
                ->acceptJson()
                ->asJson()
                ->post(self::GRAPHQL, [
                    'query' => self::QUERY,
                    'variables' => [
                        'input' => [
                            'isService' => null,
                            'exportType' => $exportType,
                            'startDate' => null,
                            'endDate' => null,
                            'code' => $sstid,
                            'title' => '',
                        ],
                    ],
                ]);
        } catch (\Throwable $e) {
            report($e);
            throw new RuntimeException('ارتباط با فهرست رسمی شناسه کالا برقرار نشد. عنوان و نرخ را دستی وارد کنید.');
        }

        if (! $response->successful()) {
            throw new RuntimeException('فهرست رسمی شناسه کالا پاسخ نداد. عنوان و نرخ را دستی وارد کنید.');
        }

        $payload = $response->json();
        $result = is_array($payload) ? ($payload['data']['GetInformationWithIDFilter'] ?? null) : null;
        if (! is_array($result)) {
            throw new RuntimeException('پاسخ فهرست رسمی شناسه کالا قابل خواندن نیست. عنوان و نرخ را دستی وارد کنید.');
        }

        $status = (int) ($result['statusCode'] ?? 0);
        $fileName = trim((string) ($result['data']['fileName'] ?? ''));
        if ($status === 402 || $fileName === '') {
            return null;
        }
        if ($status !== 200) {
            $message = trim((string) ($result['message'] ?? ''));
            throw new RuntimeException($message !== '' ? $message : 'فهرست رسمی شناسه کالا پاسخ نداد. عنوان و نرخ را دستی وارد کنید.');
        }
        if (! preg_match('/^[A-Za-z0-9._-]+\.zip$/', $fileName)) {
            throw new RuntimeException('نام فایل فهرست رسمی شناسه کالا معتبر نیست.');
        }

        return $fileName;
    }

    /**
     * @return array{sstid: string, title: string, vat_rate: float, taxable: string|null, type: string|null, expiration_date: string|null, expired: bool}|null
     */
    private function readExport(string $fileName, string $sstid): ?array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('خواندن فایل فهرست رسمی روی سرور ممکن نیست.');
        }

        $timeout = max(10, (int) config('services.moadian.stuff_lookup_timeout', 25));
        try {
            $response = Http::withOptions(OutboundHttp::sslOptions())
                ->timeout($timeout)
                ->withHeaders(['Accept' => 'application/zip, application/octet-stream, */*'])
                ->get(self::DOWNLOAD.rawurlencode($fileName));
        } catch (\Throwable $e) {
            report($e);
            throw new RuntimeException('دریافت فایل فهرست رسمی شناسه کالا انجام نشد. عنوان و نرخ را دستی وارد کنید.');
        }

        if (! $response->successful()) {
            throw new RuntimeException('دریافت فایل فهرست رسمی شناسه کالا انجام نشد. عنوان و نرخ را دستی وارد کنید.');
        }

        $binary = $response->body();
        if ($binary === '' || strlen($binary) > 15_000_000) {
            throw new RuntimeException('فایل فهرست رسمی شناسه کالا قابل استفاده نیست.');
        }

        $zipPath = tempnam(sys_get_temp_dir(), 'stuff');
        if ($zipPath === false) {
            throw new RuntimeException('فایل موقت فهرست رسمی ساخته نشد.');
        }

        try {
            file_put_contents($zipPath, $binary);
            $zip = new ZipArchive;
            if ($zip->open($zipPath) !== true) {
                throw new RuntimeException('فایل فهرست رسمی شناسه کالا باز نشد.');
            }

            try {
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = (string) $zip->getNameIndex($i);
                    $contents = $zip->getFromIndex($i);
                    if (! is_string($contents) || $contents === '') {
                        continue;
                    }
                    $row = str_ends_with(strtolower($name), '.xml')
                        ? $this->findInXml($contents, $sstid)
                        : (str_ends_with(strtolower($name), '.csv') ? $this->findInCsv($contents, $sstid) : null);
                    if ($row !== null) {
                        return $row;
                    }
                }
            } finally {
                $zip->close();
            }
        } finally {
            @unlink($zipPath);
        }

        return null;
    }

    /**
     * @return array{sstid: string, title: string, vat_rate: float, taxable: string|null, type: string|null, expiration_date: string|null, expired: bool}|null
     */
    private function findInCsv(string $contents, string $sstid): ?array
    {
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents;
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new RuntimeException('خواندن فایل فهرست رسمی انجام نشد.');
        }
        fwrite($handle, $contents);
        rewind($handle);

        $header = fgetcsv($handle, 0, ',', '"', '');
        if (! is_array($header)) {
            fclose($handle);

            return null;
        }
        $header = array_map(fn ($col) => trim((string) $col), $header);

        while (($cols = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            if (! is_array($cols) || $cols === [null]) {
                continue;
            }
            $row = [];
            foreach ($header as $index => $name) {
                $row[$name] = trim((string) ($cols[$index] ?? ''));
            }
            $mapped = $this->mapRow($row, $sstid);
            if ($mapped !== null) {
                fclose($handle);

                return $mapped;
            }
        }
        fclose($handle);

        return null;
    }

    /**
     * @return array{sstid: string, title: string, vat_rate: float, taxable: string|null, type: string|null, expiration_date: string|null, expired: bool}|null
     */
    private function findInXml(string $contents, string $sstid): ?array
    {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($contents, 'SimpleXMLElement', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($xml === false) {
            throw new RuntimeException('فایل فهرست رسمی شناسه کالا خوانده نشد.');
        }

        foreach ($xml->ProductSet as $item) {
            $mapped = $this->mapRow([
                'ID' => trim((string) $item->ID),
                'DescriptionOfID' => trim((string) $item->DescriptionOfID),
                'Vat' => trim((string) $item->Vat),
                'Taxable' => trim((string) $item->Taxable),
                'Type' => trim((string) $item->Type),
                'ExpirationDate' => trim((string) $item->ExpirationDate),
            ], $sstid);
            if ($mapped !== null) {
                return $mapped;
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $row
     * @return array{sstid: string, title: string, vat_rate: float, taxable: string|null, type: string|null, expiration_date: string|null, expired: bool}|null
     */
    private function mapRow(array $row, string $sstid): ?array
    {
        if (self::digits((string) ($row['ID'] ?? '')) !== $sstid) {
            return null;
        }

        $title = trim((string) ($row['DescriptionOfID'] ?? ''));
        $vatRaw = str_replace(['٪', '%', ','], '', trim((string) ($row['Vat'] ?? '')));
        if ($title === '' || $vatRaw === '' || ! is_numeric($vatRaw)) {
            throw new RuntimeException('عنوان یا نرخ مالیات این شناسه در فهرست رسمی کامل نیست. مقدار را دستی وارد کنید.');
        }

        $expiration = trim((string) ($row['ExpirationDate'] ?? ''));
        $expiration = $expiration !== '' ? $expiration : null;
        $today = Jalalian::now()->format('Y-m-d');

        return [
            'sstid' => $sstid,
            'title' => $title,
            'vat_rate' => (float) $vatRaw,
            'taxable' => trim((string) ($row['Taxable'] ?? '')) ?: null,
            'type' => trim((string) ($row['Type'] ?? '')) ?: null,
            'expiration_date' => $expiration,
            'expired' => $expiration !== null && $expiration < $today,
        ];
    }
}
