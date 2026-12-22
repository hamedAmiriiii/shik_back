-- دادهٔ آزمایشی صنف عکاسی + ورود با هر نقش
-- رمز همه حساب‌ها: Senf123456
-- شماره‌ها فقط برای تست هستند و حساب واقعی را تغییر نمی‌دهند.

SET NAMES utf8mb4;
SET @now := NOW();
SET @pass := '$2a$10$GP03Go5rUreBWOFpxigMoekN2EU9hdo0Wj2ECa2tz0FR9eGpPPdLe';
SET @city_id := (SELECT id FROM cities ORDER BY id LIMIT 1);
SET @city_id_2 := (SELECT id FROM cities ORDER BY id LIMIT 1 OFFSET 1);

-- نقش‌ها
INSERT INTO roles (id, name, created_at, updated_at)
SELECT 1, 'ادمین', @now, @now FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM roles WHERE id = 1);
INSERT INTO roles (id, name, created_at, updated_at)
SELECT 2, 'فروشگاه', @now, @now FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM roles WHERE id = 2);
INSERT INTO roles (id, name, created_at, updated_at)
SELECT 3, 'فیلم بردار', @now, @now FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM roles WHERE id = 3);
INSERT INTO roles (id, name, created_at, updated_at)
SELECT 4, 'عکاس', @now, @now FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM roles WHERE id = 4);
INSERT INTO roles (id, name, created_at, updated_at)
SELECT 5, 'فیلم بردار هوایی', @now, @now FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM roles WHERE id = 5);

-- جدول‌های صنف اگر روی سرور نباشند
CREATE TABLE IF NOT EXISTS talars (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  city_id BIGINT UNSIGNED NULL,
  name VARCHAR(255) NOT NULL,
  phone VARCHAR(11) NOT NULL,
  status ENUM('در انتظار بررسی','تایید شده','رد شده') NOT NULL DEFAULT 'تایید شده',
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS gardens (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  city_id BIGINT UNSIGNED NULL,
  name VARCHAR(255) NOT NULL,
  phone VARCHAR(11) NOT NULL,
  status ENUM('در انتظار بررسی','تایید شده','رد شده') NOT NULL DEFAULT 'تایید شده',
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ceremonies (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  talar_id INT UNSIGNED NOT NULL,
  garden_id INT UNSIGNED NOT NULL,
  atelier_id INT UNSIGNED NOT NULL,
  groom_full_name VARCHAR(255) NOT NULL,
  groom_phone VARCHAR(255) NOT NULL,
  groom_national_code VARCHAR(255) NOT NULL,
  date TIMESTAMP NOT NULL,
  status ENUM('در انتظار بررسی','تایید شده','رد شده') NOT NULL DEFAULT 'در انتظار بررسی',
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS leaves (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  date_from TIMESTAMP NOT NULL,
  date_to TIMESTAMP NULL,
  status ENUM('در انتظار بررسی','تایید شده','رد شده') NOT NULL DEFAULT 'در انتظار بررسی',
  user_id INT NOT NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ceremony_cameraman (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ceremony_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ceremony_photographer (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ceremony_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ceremony_air_cameraman (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ceremony_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- پاک‌سازی فقط داده‌های تست قبلی با همین شماره‌ها
DELETE FROM ceremony_cameraman WHERE user_id IN (SELECT id FROM users WHERE phone IN ('09001000001','09001000002','09001000003','09001000004','09001000005','09001000006','09001000007'));
DELETE FROM ceremony_photographer WHERE user_id IN (SELECT id FROM users WHERE phone IN ('09001000001','09001000002','09001000003','09001000004','09001000005','09001000006','09001000007'));
DELETE FROM ceremony_air_cameraman WHERE user_id IN (SELECT id FROM users WHERE phone IN ('09001000001','09001000002','09001000003','09001000004','09001000005','09001000006','09001000007'));
DELETE FROM leaves WHERE user_id IN (SELECT id FROM users WHERE phone IN ('09001000001','09001000002','09001000003','09001000004','09001000005','09001000006','09001000007'));
DELETE FROM ceremonies WHERE groom_phone IN ('09120000001','09120000002');
DELETE FROM talars WHERE phone IN ('09121110001','09121110002','09121110005');
DELETE FROM gardens WHERE phone IN ('09121110003','09121110004','09121110006');
DELETE FROM log_sms WHERE receivers IN ('09001000001','09001000002','09001000003','09001000004','09001000005','09001000007');
DELETE FROM role_user WHERE user_id IN (SELECT id FROM users WHERE phone IN ('09001000001','09001000002','09001000003','09001000004','09001000005','09001000006','09001000007'));
DELETE FROM users WHERE phone IN ('09001000001','09001000002','09001000003','09001000004','09001000005','09001000006','09001000007');
DELETE FROM ateliers WHERE code IN ('senf-fake-1','senf-fake-2');

INSERT INTO ateliers (name, code, address, business_license, created_at, updated_at)
VALUES
  ('آتلیه تست صنف', 'senf-fake-1', 'کرمان', '-', @now, @now),
  ('آتلیه در انتظار', 'senf-fake-2', 'کرمان', '-', @now, @now);

SET @atelier1 := (SELECT id FROM ateliers WHERE code = 'senf-fake-1' LIMIT 1);
SET @atelier2 := (SELECT id FROM ateliers WHERE code = 'senf-fake-2' LIMIT 1);

UPDATE ateliers SET project_type = 'senf' WHERE id IN (@atelier1, @atelier2);

INSERT INTO users (name, last_name, national_code, phone, gender, password, atelier_id, national_cart, birth_certificate, personality_image, tech_certificate, created_at, updated_at)
VALUES
  ('مدیر', 'تست', '9001000001', '09001000001', 'مرد', @pass, NULL, '-', '-', NULL, NULL, @now, @now),
  ('رضا', 'واحدی', '9001000002', '09001000002', 'مرد', @pass, @atelier1, '-', '-', NULL, NULL, @now, @now),
  ('حسین', 'فیلمی', '9001000003', '09001000003', 'مرد', @pass, @atelier1, '-', '-', NULL, '-', @now, @now),
  ('مریم', 'عکاسی', '9001000004', '09001000004', 'زن', @pass, @atelier1, '-', '-', NULL, NULL, @now, @now),
  ('نیما', 'هوایی', '9001000005', '09001000005', 'مرد', @pass, @atelier1, '-', '-', NULL, '-', @now, @now),
  ('سارا', 'منتظر', '9001000006', '09001000006', 'زن', @pass, @atelier2, '-', '-', NULL, NULL, @now, @now),
  ('مدیر', 'شهر دو', '9001000007', '09001000007', 'مرد', @pass, NULL, '-', '-', NULL, NULL, @now, @now);

UPDATE users SET project_type = 'senf', shop_staff_role = NULL, city_id = @city_id
WHERE phone IN ('09001000001','09001000002','09001000003','09001000004','09001000005','09001000006');
UPDATE users SET project_type = 'senf', shop_staff_role = NULL, city_id = COALESCE(@city_id_2, @city_id)
WHERE phone = '09001000007';

SET @admin_id := (SELECT id FROM users WHERE phone = '09001000001' LIMIT 1);
SET @guild_id := (SELECT id FROM users WHERE phone = '09001000002' LIMIT 1);
SET @film_id := (SELECT id FROM users WHERE phone = '09001000003' LIMIT 1);
SET @photo_id := (SELECT id FROM users WHERE phone = '09001000004' LIMIT 1);
SET @heli_id := (SELECT id FROM users WHERE phone = '09001000005' LIMIT 1);
SET @wait_id := (SELECT id FROM users WHERE phone = '09001000006' LIMIT 1);
SET @admin2_id := (SELECT id FROM users WHERE phone = '09001000007' LIMIT 1);

INSERT INTO role_user (user_id, role_id, status) VALUES
  (@admin_id, 1, 'تایید شده'),
  (@guild_id, 2, 'تایید شده'),
  (@film_id, 3, 'تایید شده'),
  (@photo_id, 4, 'تایید شده'),
  (@heli_id, 5, 'تایید شده'),
  (@wait_id, 2, 'در انتظار بررسی'),
  (@admin2_id, 1, 'تایید شده');

INSERT INTO talars (city_id, name, phone, status, created_at, updated_at)
VALUES
  (@city_id, 'تالار تست یک', '09121110001', 'تایید شده', @now, @now),
  (@city_id, 'تالار تست دو', '09121110002', 'در انتظار بررسی', @now, @now),
  (COALESCE(@city_id_2, @city_id), 'تالار شهر دو', '09121110005', 'تایید شده', @now, @now);

INSERT INTO gardens (city_id, name, phone, status, created_at, updated_at)
VALUES
  (@city_id, 'باغ تست یک', '09121110003', 'تایید شده', @now, @now),
  (@city_id, 'باغ تست دو', '09121110004', 'در انتظار بررسی', @now, @now),
  (COALESCE(@city_id_2, @city_id), 'باغ شهر دو', '09121110006', 'تایید شده', @now, @now);

SET @talar_id := (SELECT id FROM talars WHERE phone = '09121110001' LIMIT 1);
SET @garden_id := (SELECT id FROM gardens WHERE phone = '09121110003' LIMIT 1);

INSERT INTO ceremonies (talar_id, garden_id, atelier_id, groom_full_name, groom_phone, groom_national_code, date, status, created_at, updated_at)
VALUES
  (@talar_id, @garden_id, @atelier1, 'داماد تست یک', '09120000001', '0012345678', DATE_ADD(@now, INTERVAL 7 DAY), 'تایید شده', @now, @now),
  (@talar_id, @garden_id, @atelier1, 'داماد تست دو', '09120000002', '0012345679', DATE_ADD(@now, INTERVAL 14 DAY), 'در انتظار بررسی', @now, @now);

SET @ceremony1 := (SELECT id FROM ceremonies WHERE groom_phone = '09120000001' LIMIT 1);
SET @ceremony2 := (SELECT id FROM ceremonies WHERE groom_phone = '09120000002' LIMIT 1);

INSERT INTO ceremony_cameraman (ceremony_id, user_id, created_at, updated_at)
VALUES (@ceremony1, @film_id, @now, @now), (@ceremony2, @film_id, @now, @now);
INSERT INTO ceremony_photographer (ceremony_id, user_id, created_at, updated_at)
VALUES (@ceremony1, @photo_id, @now, @now), (@ceremony2, @photo_id, @now, @now);
INSERT INTO ceremony_air_cameraman (ceremony_id, user_id, created_at, updated_at)
VALUES (@ceremony1, @heli_id, @now, @now);

INSERT INTO leaves (date_from, date_to, status, user_id, created_at, updated_at)
VALUES
  (DATE_ADD(@now, INTERVAL 2 DAY), DATE_ADD(@now, INTERVAL 3 DAY), 'در انتظار بررسی', @film_id, @now, @now),
  (DATE_ADD(@now, INTERVAL 5 DAY), DATE_ADD(@now, INTERVAL 6 DAY), 'تایید شده', @photo_id, @now, @now),
  (DATE_ADD(@now, INTERVAL 8 DAY), DATE_ADD(@now, INTERVAL 9 DAY), 'رد شده', @heli_id, @now, @now);

INSERT INTO log_sms (text, number, receivers, creator_id, created_at, updated_at)
VALUES
  ('صنف فیلم برداری و عکاسی کد احراز هویت شما : 11111', '1000', '09001000002', @admin_id, @now, @now),
  ('ثبت مراسم تست برای واحد صنفی انجام شد', '1000', '09001000003', @admin_id, @now, @now),
  ('درخواست مرخصی عکاس ثبت شد', '1000', '09001000004', @admin_id, @now, @now);

-- سوپرادمین واقعی: 09399166196 — فقط نقش ادمین در صورت نبودن اضافه شود، رمز عوض نشود
INSERT INTO role_user (user_id, role_id, status)
SELECT id, 1, 'تایید شده'
FROM users
WHERE phone = '09399166196'
  AND NOT EXISTS (
    SELECT 1 FROM role_user WHERE role_user.user_id = users.id AND role_user.role_id = 1
  );

-- ورود از /main/login
-- ادمین شهر اول: 09001000001
-- ادمین شهر دوم: 09001000007
-- واحد صنفی: 09001000002
-- فیلم بردار: 09001000003
-- عکاس: 09001000004
-- فیلم بردار هوایی: 09001000005
-- واحد در انتظار بررسی: 09001000006
-- سوپرادمین: 09399166196
-- رمز حساب‌های فیک: Senf123456
