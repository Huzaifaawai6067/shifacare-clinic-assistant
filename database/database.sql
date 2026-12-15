-- =====================================================================
-- ShifaCare Family Clinic - AI Clinic Booking Assistant
-- Import this file in phpMyAdmin (Import tab) into your EMPTY database.
-- Compatible with MySQL 5.7+ / 8.x and MariaDB 10.3+ (InnoDB, utf8mb4).
-- All demo users have the password: Demo123!
-- This is a FICTIONAL demo. No real patient data.
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS rate_limits;
DROP TABLE IF EXISTS conversation_state;
DROP TABLE IF EXISTS chat_messages;
DROP TABLE IF EXISTS pending_confirmations;
DROP TABLE IF EXISTS change_logs;
DROP TABLE IF EXISTS appointments;
DROP TABLE IF EXISTS doctors;
DROP TABLE IF EXISTS users;
DROP TABLE IF EXISTS settings;

SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------------------------------------------------
-- users: patients and reception. Passwords are bcrypt hashes.
-- ---------------------------------------------------------------------
CREATE TABLE users (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    email         VARCHAR(190) NOT NULL,
    full_name     VARCHAR(120) NOT NULL,
    role          ENUM('PATIENT','RECEPTION') NOT NULL DEFAULT 'PATIENT',
    password_hash VARCHAR(255) NOT NULL,
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- doctors: working_days uses ISO weekday numbers (1=Mon ... 7=Sun)
-- ---------------------------------------------------------------------
CREATE TABLE doctors (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    full_name     VARCHAR(120) NOT NULL,
    specialty     VARCHAR(120) NOT NULL,
    working_days  VARCHAR(20)  NOT NULL,
    start_time    TIME NOT NULL,
    end_time      TIME NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- appointments
-- active_flag is 1 only for BOOKED rows and NULL otherwise. Because a
-- UNIQUE index allows many NULLs, cancelled rows never block a slot,
-- but two BOOKED rows for the same doctor + time are impossible at the
-- database level (even if two patients confirm at the same moment).
-- ---------------------------------------------------------------------
CREATE TABLE appointments (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    patient_id    INT UNSIGNED NOT NULL,
    doctor_id     INT UNSIGNED NOT NULL,
    slot_datetime DATETIME NOT NULL,
    status        ENUM('BOOKED','CANCELLED') NOT NULL DEFAULT 'BOOKED',
    reason        VARCHAR(255) NULL,
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    active_flag   TINYINT GENERATED ALWAYS AS (
                      CASE WHEN status = 'BOOKED' THEN 1 ELSE NULL END
                  ) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_active_slot (doctor_id, slot_datetime, active_flag),
    KEY idx_appointments_patient (patient_id, status, slot_datetime),
    KEY idx_appointments_slot (slot_datetime),
    CONSTRAINT fk_appointments_patient FOREIGN KEY (patient_id) REFERENCES users (id),
    CONSTRAINT fk_appointments_doctor  FOREIGN KEY (doctor_id)  REFERENCES doctors (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- change_logs: every successful booking / reschedule / cancellation
-- ---------------------------------------------------------------------
CREATE TABLE change_logs (
    id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
    appointment_id     INT UNSIGNED NOT NULL,
    patient_id         INT UNSIGNED NOT NULL,
    doctor_id          INT UNSIGNED NOT NULL,
    action             ENUM('BOOKED','RESCHEDULED','CANCELLED') NOT NULL,
    old_datetime       DATETIME NULL,
    new_datetime       DATETIME NULL,
    old_status         ENUM('BOOKED','CANCELLED') NULL,
    new_status         ENUM('BOOKED','CANCELLED') NOT NULL,
    changed_by_user_id INT UNSIGNED NOT NULL,
    changed_by_role    ENUM('PATIENT','RECEPTION') NOT NULL,
    created_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_change_logs_created (created_at),
    KEY idx_change_logs_appointment (appointment_id),
    CONSTRAINT fk_change_logs_appointment FOREIGN KEY (appointment_id) REFERENCES appointments (id) ON DELETE CASCADE,
    CONSTRAINT fk_change_logs_patient FOREIGN KEY (patient_id) REFERENCES users (id),
    CONSTRAINT fk_change_logs_doctor  FOREIGN KEY (doctor_id)  REFERENCES doctors (id),
    CONSTRAINT fk_change_logs_user    FOREIGN KEY (changed_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- pending_confirmations: server-side proposals waiting for Confirm.
-- Only a SHA-256 hash of the token is stored.
-- ---------------------------------------------------------------------
CREATE TABLE pending_confirmations (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    token_hash     CHAR(64) NOT NULL,
    user_id        INT UNSIGNED NOT NULL,
    action         ENUM('BOOK','RESCHEDULE','CANCEL') NOT NULL,
    appointment_id INT UNSIGNED NULL,
    doctor_id      INT UNSIGNED NOT NULL,
    old_datetime   DATETIME NULL,
    new_datetime   DATETIME NULL,
    snapshot_json  TEXT NULL,
    reset_version  INT UNSIGNED NOT NULL,
    status         ENUM('PENDING','CONFIRMED','DISCARDED') NOT NULL DEFAULT 'PENDING',
    expires_at     DATETIME NOT NULL,
    created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    used_at        DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pending_token (token_hash),
    KEY idx_pending_user (user_id, status),
    CONSTRAINT fk_pending_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- chat_messages + conversation_state: chat memory per patient
-- (stored in the database so it survives refresh and other devices,
--  and so Reset can clear every patient's chat).
-- ---------------------------------------------------------------------
CREATE TABLE chat_messages (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id    INT UNSIGNED NOT NULL,
    role       ENUM('user','assistant') NOT NULL,
    content    TEXT NOT NULL,
    source     VARCHAR(20) NOT NULL DEFAULT 'system',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_chat_user (user_id, id),
    CONSTRAINT fk_chat_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE conversation_state (
    user_id    INT UNSIGNED NOT NULL,
    state_json TEXT NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    CONSTRAINT fk_state_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- settings: single row. reset_version increases on every Reset so that
-- old confirmation tokens and chat sessions become invalid.
-- ---------------------------------------------------------------------
CREATE TABLE settings (
    id            TINYINT UNSIGNED NOT NULL,
    reset_version INT UNSIGNED NOT NULL DEFAULT 1,
    updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- rate_limits: simple fixed-window counters (login, chat)
-- ---------------------------------------------------------------------
CREATE TABLE rate_limits (
    bucket       VARCHAR(190) NOT NULL,
    window_start INT UNSIGNED NOT NULL,
    hits         INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (bucket)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- SEED DATA (exactly as in the Student Challenge Pack)
-- =====================================================================
INSERT INTO settings (id, reset_version) VALUES (1, 1);

-- Password for every user: Demo123!  (bcrypt hash, verified with password_verify)
INSERT INTO users (id, email, full_name, role, password_hash) VALUES
(1, 'reception@shifacare.example', 'Reception Admin', 'RECEPTION', '$2y$10$2C/kp4CAdZ5eWfhIxnTRaOq2xWfsSv.i0j7CvwnXGHbLsFKg7dtkC'),
(2, 'bilal@shifacare.example',     'Bilal Hassan',    'PATIENT',   '$2y$10$2C/kp4CAdZ5eWfhIxnTRaOq2xWfsSv.i0j7CvwnXGHbLsFKg7dtkC'),
(3, 'usama@shifacare.example',     'Usama Tariq',     'PATIENT',   '$2y$10$2C/kp4CAdZ5eWfhIxnTRaOq2xWfsSv.i0j7CvwnXGHbLsFKg7dtkC'),
(4, 'rabia@shifacare.example',     'Rabia Anwar',     'PATIENT',   '$2y$10$2C/kp4CAdZ5eWfhIxnTRaOq2xWfsSv.i0j7CvwnXGHbLsFKg7dtkC'),
(5, 'hira@shifacare.example',      'Hira Siddiqui',   'PATIENT',   '$2y$10$2C/kp4CAdZ5eWfhIxnTRaOq2xWfsSv.i0j7CvwnXGHbLsFKg7dtkC');

INSERT INTO doctors (id, full_name, specialty, working_days, start_time, end_time) VALUES
(1, 'Dr. Nadia Rehman', 'General Physician',        '1,2,3,4,5', '10:00:00', '13:00:00'),
(2, 'Dr. Kashif Mir',   'Dentist',                  '1,3,5',     '15:00:00', '18:00:00'),
(3, 'Dr. Amna Farooq',  'Paediatrician (children)', '2,4',       '11:00:00', '14:00:00');

INSERT INTO appointments (id, patient_id, doctor_id, slot_datetime, status, reason) VALUES
(1, 2, 1, '2026-12-17 11:00:00', 'BOOKED', 'Seed appointment'),
(2, 3, 2, '2026-12-16 16:00:00', 'BOOKED', 'Seed appointment'),
(3, 4, 3, '2026-12-17 11:00:00', 'BOOKED', 'Seed appointment (for her child)');
