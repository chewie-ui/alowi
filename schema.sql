-- Base de données de l'application (MySQL / MariaDB).
-- À importer une fois dans phpMyAdmin, ou : mysql -h HOTE -u UTILISATEUR -p BASE < schema.sql

CREATE TABLE IF NOT EXISTS throttle (
  k            CHAR(64)     PRIMARY KEY,
  hits         INT UNSIGNED NOT NULL DEFAULT 0,
  window_start DATETIME     NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS users (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email           VARCHAR(190) NOT NULL UNIQUE,
  password_hash   VARCHAR(255) NOT NULL,
  name            VARCHAR(120) NOT NULL,
  phone           VARCHAR(40)  NOT NULL DEFAULT '',
  is_admin        TINYINT(1)   NOT NULL DEFAULT 0,
  had_trial       TINYINT(1)   NOT NULL DEFAULT 0,
  disabled        TINYINT(1)   NOT NULL DEFAULT 0,
  google_sub      VARCHAR(64)  NULL UNIQUE,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Une entreprise par compte : sa fiche (commune à tous ses assistants).
-- Les colonnes status/vapi_*/ai_number/extra sont anciennes : elles ont été reprises dans la table agents.
CREATE TABLE IF NOT EXISTS businesses (
  id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id              INT UNSIGNED NOT NULL UNIQUE,
  company              VARCHAR(160) NOT NULL DEFAULT '',
  trade                VARCHAR(120) NOT NULL DEFAULT '',
  services             TEXT         NULL,
  zone                 TEXT         NULL,
  hours                VARCHAR(600) NOT NULL DEFAULT '',
  hours_json           TEXT         NULL,          -- horaires choisis jour par jour (vide = phrase écrite à la main)
  extra                TEXT         NULL,
  owner_mobile         VARCHAR(40)  NOT NULL DEFAULT '',
  owner_email          VARCHAR(190) NOT NULL DEFAULT '',
  status               ENUM('incomplete','pending','active','paused') NOT NULL DEFAULT 'incomplete',
  vapi_assistant_id    VARCHAR(80)  NULL,
  vapi_phone_number_id VARCHAR(80)  NULL,
  ai_number            VARCHAR(40)  NULL,
  alert80_period       DATETIME     NULL,
  alert100_period      DATETIME     NULL,
  bonus_minutes        INT UNSIGNED NOT NULL DEFAULT 0,
  bonus_since          DATETIME     NULL,
  topup_minutes        INT UNSIGNED NOT NULL DEFAULT 0, -- minutes rechargées restantes (n'expirent pas)
  allow_overage        TINYINT(1)   NOT NULL DEFAULT 0,
  limit_hit            TINYINT(1)   NOT NULL DEFAULT 0,
  sms_addon            TINYINT(1)   NOT NULL DEFAULT 0,
  admin_notes          TEXT         NULL,
  updated_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_business_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_assistant (vapi_assistant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Les assistants d'une entreprise : chacun a son type, ses consignes, son agent ElevenLabs et son numéro
CREATE TABLE IF NOT EXISTS agents (
  id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  business_id          INT UNSIGNED NOT NULL,
  type                 VARCHAR(20)  NOT NULL DEFAULT 'permanence',
  name                 VARCHAR(80)  NOT NULL DEFAULT '',
  greeting             VARCHAR(400) NOT NULL DEFAULT '',
  voice_id             VARCHAR(64)  NULL,          -- voix ElevenLabs choisie par le client (vide = voix par défaut)
  knowledge            MEDIUMTEXT   NULL,
  instructions         TEXT         NULL,
  status               ENUM('incomplete','pending','active','paused') NOT NULL DEFAULT 'incomplete',
  vapi_assistant_id    VARCHAR(80)  NULL,
  vapi_phone_number_id VARCHAR(80)  NULL,
  ai_number            VARCHAR(40)  NULL,
  twilio_sid           VARCHAR(64)  NULL,
  engine               VARCHAR(20)  NULL,          -- 'elevenlabs' (vapi_* = IDs de l'agent et du numéro chez ElevenLabs)
  created_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_agent_business FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE,
  INDEX idx_agent_assistant (vapi_assistant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscriptions (
  id                     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id                INT UNSIGNED NOT NULL UNIQUE,
  stripe_customer_id     VARCHAR(80)  NOT NULL,
  stripe_subscription_id VARCHAR(80)  NULL,
  plan                   VARCHAR(20)  NULL,
  status                 VARCHAR(30)  NOT NULL DEFAULT 'none',
  period_start           DATETIME     NULL,
  period_end             DATETIME     NULL,
  cancel_at_period_end   TINYINT(1)   NOT NULL DEFAULT 0,
  updated_at             DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_sub_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_customer (stripe_customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS calls (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  business_id     INT UNSIGNED NOT NULL,
  agent_id        INT UNSIGNED NULL,
  vapi_call_id    VARCHAR(80)  NOT NULL UNIQUE,
  started_at      DATETIME     NOT NULL,
  duration_sec    INT UNSIGNED NOT NULL DEFAULT 0,
  billed_minutes  INT UNSIGNED NOT NULL DEFAULT 0,
  extra_minutes   INT UNSIGNED NOT NULL DEFAULT 0,
  caller          VARCHAR(40)  NOT NULL DEFAULT '',
  summary         TEXT         NULL,
  data_json       TEXT         NULL,
  ended_reason    VARCHAR(80)  NOT NULL DEFAULT '',
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_call_business FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE,
  CONSTRAINT fk_call_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE SET NULL,
  INDEX idx_business_date (business_id, started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS password_resets (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id     INT UNSIGNED NOT NULL,
  token_hash  CHAR(64)     NOT NULL UNIQUE,
  expires_at  DATETIME     NOT NULL,
  used        TINYINT(1)   NOT NULL DEFAULT 0,
  CONSTRAINT fk_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Journal des webhooks Stripe déjà traités (évite de traiter deux fois le même événement)
CREATE TABLE IF NOT EXISTS stripe_events (
  id          VARCHAR(80) PRIMARY KEY,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Recharges de minutes (achat Stripe, ajout admin, démo)
CREATE TABLE IF NOT EXISTS topups (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  business_id   INT UNSIGNED NOT NULL,
  minutes       INT UNSIGNED NOT NULL,
  amount_cents  INT UNSIGNED NOT NULL DEFAULT 0,
  source        VARCHAR(20)  NOT NULL,
  ref           VARCHAR(120) NULL UNIQUE,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_topup_business (business_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
