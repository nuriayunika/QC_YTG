-- =====================================================================
-- Struktur database QC YTG (Final Check Sheet Generator Set) - versi 2
-- Database: db_qc_ytg
--
-- Dipakai untuk PASANG BARU. Untuk server yang sudah berisi data versi lama
-- (tabel checksheet_results), jangan pakai file ini: jalankan
--   php database/migrasi_v2.php            (pratinjau)
--   php database/migrasi_v2.php --jalankan
--
-- Arsitektur sama dengan QC Product (Final Inspection):
--   checksheet_data       : header checksheet (1 baris per engine yang diperiksa)
--   checksheet_checklist  : hasil per item (snapshot nama item saat diisi)
--   approvals             : 1 baris per level approval (Foreman -> Supervisor -> Manager).
--                           Status dihitung dari tabel ini; saat rework, baris approval
--                           record itu dihapus sehingga alur approval mulai lagi dari Foreman.
--   users                 : kolom sama dengan db_qc_user.users (+ jabatan & level_akses),
--                           supaya nanti mudah digabung ke akun gabungan One Yadin.
-- Aman dijalankan ulang (CREATE TABLE IF NOT EXISTS / INSERT IGNORE).
-- =====================================================================

CREATE DATABASE IF NOT EXISTS db_qc_ytg CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
USE db_qc_ytg;

CREATE TABLE IF NOT EXISTS users (
  id_user               INT(11)      NOT NULL AUTO_INCREMENT,
  nik                   VARCHAR(50)  NOT NULL,
  nama_lengkap          VARCHAR(100) NOT NULL,
  email                 VARCHAR(100) NULL DEFAULT NULL,
  password              VARCHAR(255) NOT NULL,
  jabatan               ENUM('operator','foreman','supervisor','manager','admin_sistem') NOT NULL DEFAULT 'operator',
  level_akses           ENUM('superadmin','admin','user') NOT NULL DEFAULT 'user',
  status                TINYINT(1)   NOT NULL DEFAULT 1,
  wajib_ganti_password  TINYINT(1)   NOT NULL DEFAULT 0,
  created_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME     NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id_user),
  UNIQUE KEY uk_nik (nik)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Token "Lupa password" (hanya hash sha256 yang disimpan, sekali pakai)
CREATE TABLE IF NOT EXISTS password_reset (
  id          INT(11)     NOT NULL AUTO_INCREMENT,
  id_user     INT(11)     NOT NULL,
  token_hash  CHAR(64)    NOT NULL,
  expires_at  DATETIME    NOT NULL,
  used_at     DATETIME    NULL DEFAULT NULL,
  created_at  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ip          VARCHAR(45) NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_token_hash (token_hash),
  KEY idx_user_created (id_user, created_at),
  CONSTRAINT fk_password_reset_user FOREIGN KEY (id_user) REFERENCES users (id_user) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS models (
  id            INT(11)     NOT NULL AUTO_INCREMENT,
  model_name    VARCHAR(50) NOT NULL,
  engine_model  VARCHAR(50) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY model_name (model_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS checklist_master (
  item_code      VARCHAR(10)  NOT NULL,
  category_no    INT(11)      NOT NULL,
  category_name  VARCHAR(100) NOT NULL,
  item_order     INT(11)      NOT NULL,
  item_label     VARCHAR(150) NOT NULL,
  PRIMARY KEY (item_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS checksheet_data (
  id            INT(11)      NOT NULL AUTO_INCREMENT,
  inspect_date  DATE         NOT NULL,
  model         VARCHAR(50)  NOT NULL,
  voltage       VARCHAR(30)  NOT NULL,
  frequency     VARCHAR(10)  NOT NULL,
  destination   VARCHAR(255) NOT NULL,
  engine_model  VARCHAR(50)  NULL DEFAULT NULL,
  engine_no     VARCHAR(100) NOT NULL,
  generator_no  VARCHAR(100) NOT NULL,
  frame_no      VARCHAR(100) NOT NULL,
  noted         TEXT         NULL,
  operator_nik  VARCHAR(50)  NULL DEFAULT NULL,
  operator_name VARCHAR(100) NULL DEFAULT NULL,
  foto_1        VARCHAR(255) NULL DEFAULT NULL,
  foto_2        VARCHAR(255) NULL DEFAULT NULL,
  foto_3        VARCHAR(255) NULL DEFAULT NULL,
  foto_4        VARCHAR(255) NULL DEFAULT NULL,
  foto_5        VARCHAR(255) NULL DEFAULT NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  is_reworked   TINYINT(1)   NOT NULL DEFAULT 0,
  reworked_by   VARCHAR(100) NULL DEFAULT NULL,
  reworked_at   DATETIME     NULL DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_engine_no (engine_no),
  KEY idx_inspect_date (inspect_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS checksheet_checklist (
  id             INT(11)      NOT NULL AUTO_INCREMENT,
  cs_id          INT(11)      NOT NULL,
  item_code      VARCHAR(10)  NOT NULL,
  category_no    INT(11)      NOT NULL,
  category_name  VARCHAR(100) NOT NULL,
  item_order     INT(11)      NOT NULL,
  item_name      VARCHAR(150) NOT NULL,
  result         VARCHAR(10)  NOT NULL DEFAULT '',
  repair_note    TEXT         NULL,
  PRIMARY KEY (id),
  KEY idx_cs (cs_id),
  CONSTRAINT fk_checklist_cs FOREIGN KEY (cs_id) REFERENCES checksheet_data (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS approvals (
  id              INT(11)      NOT NULL AUTO_INCREMENT,
  checksheet_id   INT(11)      NOT NULL,
  role            ENUM('Foreman','Supervisor','Manager') NOT NULL,
  approved_by     VARCHAR(100) NOT NULL,
  approved_by_nik VARCHAR(50)  NULL DEFAULT NULL,
  status          VARCHAR(20)  NOT NULL DEFAULT 'approved',
  rejection_note  TEXT         NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_checksheet_role (checksheet_id, role),
  CONSTRAINT fk_approvals_cs FOREIGN KEY (checksheet_id) REFERENCES checksheet_data (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------------
-- Data master awal (model YTG & checklist pemeriksaan)
-- ---------------------------------------------------------------------
INSERT IGNORE INTO models (model_name, engine_model) VALUES
  ('YTG 5.0 SE', 'TF90M-E2GN'),
  ('YTG 5.0 SM', 'TF90M-GN'),
  ('YTG 6.5 SE', 'TF120M-E2GN'),
  ('YTG 6.5 SM', 'TF120M-GN'),
  ('YTG 6.5 TE', 'TF90M-E2GN'),
  ('YTG 6.5 TM', 'TF90M-GN'),
  ('YTG 10 SE', 'TF160-E2GN'),
  ('YTG 10 SM', 'TF160-GN'),
  ('YTG 9 TE', 'TF120M-E2GN'),
  ('YTG 9 TM', 'TF120M-GN'),
  ('YTG 12.5 TE', 'TF160-E2GN'),
  ('YTG 12.5 TM', 'TF160-GN'),
  ('YTG 15 TE', 'TS190R2-EGN'),
  ('YTG 15 TM', 'TS190R2-GN');

INSERT IGNORE INTO checklist_master (item_code, category_no, category_name, item_order, item_label) VALUES
  ('1-1', 1, 'Welding', 1, 'Common Bed'),
  ('1-2', 1, 'Welding', 2, 'Frame'),
  ('2-1', 2, 'Painting', 1, 'Common Bed'),
  ('2-2', 2, 'Painting', 2, 'Frame'),
  ('3-1', 3, 'Engine Mounting', 1, 'Tightening Bolt 250 KGF.M'),
  ('3-2', 3, 'Engine Mounting', 2, 'Engine Mounting'),
  ('4-1', 4, 'Tightening Bolt', 1, 'Engine Bolt'),
  ('4-2', 4, 'Tightening Bolt', 2, 'Generator Bolt'),
  ('4-3', 4, 'Tightening Bolt', 3, 'Stoper Bolt'),
  ('5-1', 5, 'Panel Box', 1, 'Tightening Bolt'),
  ('5-2', 5, 'Panel Box', 2, 'Amp Meter'),
  ('5-3', 5, 'Panel Box', 3, 'Volt Meter'),
  ('5-4', 5, 'Panel Box', 4, 'No Fuse Bracker'),
  ('5-5', 5, 'Panel Box', 5, 'Pilot Lamp'),
  ('5-6', 5, 'Panel Box', 6, 'Output Terminal'),
  ('5-7', 5, 'Panel Box', 7, 'Sticker'),
  ('6-1', 6, 'Cover Belt', 1, 'Tightening Bolt'),
  ('6-2', 6, 'Cover Belt', 2, 'Sticker Starter-Electric'),
  ('6-3', 6, 'Cover Belt', 3, 'Caution Sticker'),
  ('7-1', 7, 'Starting', 1, 'Manual'),
  ('7-2', 7, 'Starting', 2, 'Cable Electric'),
  ('7-3', 7, 'Starting', 3, 'Electric'),
  ('8-1', 8, 'Sticker', 1, 'Engine Sticker'),
  ('8-2', 8, 'Sticker', 2, 'Generator Sticker'),
  ('8-3', 8, 'Sticker', 3, 'Caution V-Belt'),
  ('8-4', 8, 'Sticker', 4, 'Caution Electric'),
  ('8-5', 8, 'Sticker', 5, 'Caution Engine'),
  ('9-1', 9, 'Tool Set', 1, 'Fuel Oil Filter (1 Pc)'),
  ('9-2', 9, 'Tool Set', 2, 'Cogged V-Belt Radiator (1 Pc)'),
  ('9-3', 9, 'Tool Set', 3, 'Wrench 10-12 (1 Pc)'),
  ('9-4', 9, 'Tool Set', 4, 'Wrench 14-17 (1 Pc)'),
  ('9-5', 9, 'Tool Set', 5, 'Wrench 19-22 (1 Pc)'),
  ('9-6', 9, 'Tool Set', 6, 'Driver (-) (+) (1 Pc)'),
  ('9-7', 9, 'Tool Set', 7, 'Manual Book Altern (1 Pc)'),
  ('9-8', 9, 'Tool Set', 8, 'Manual Book Engine (1 Pc)'),
  ('10-1', 10, 'Accessories', 1, 'Hex Bolt M10 x 20 (16 Pcs)'),
  ('10-2', 10, 'Accessories', 2, 'Spring Washer (16 Pcs)'),
  ('10-3', 10, 'Accessories', 3, 'Flange Washer (16 Pcs)'),
  ('10-4', 10, 'Accessories', 4, 'Wing Nut M10 (2 Pcs)'),
  ('10-5', 10, 'Accessories', 5, 'Rubber Wheel (4 Pcs)'),
  ('10-6', 10, 'Accessories', 6, 'Bolt Clamp Accu (2 Pcs)'),
  ('10-7', 10, 'Accessories', 7, 'Clamp Accu (1 Pc)'),
  ('10-8', 10, 'Accessories', 8, 'Cup YTG (1 Pc)'),
  ('10-9', 10, 'Accessories', 9, 'Jacket (1 Pc)'),
  ('11-1', 11, 'Alternator', 1, 'Cutting Merk Mecc Alte'),
  ('12-1', 12, 'V-Belt Engine', 1, 'Perpendicularity'),
  ('13-1', 13, 'Tension Belt', 1, 'Inside'),
  ('13-2', 13, 'Tension Belt', 2, 'Middle'),
  ('13-3', 13, 'Tension Belt', 3, 'Outside');

-- Akun pertama (Superadmin) dibuat lewat command line, supaya password tidak
-- tersimpan di repository:
--   php database/buat_superadmin.php
