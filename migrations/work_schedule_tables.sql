-- Daily Work Schedule (modules/work_schedule)
-- Who works where each day, where each worker lives, and the drive time
-- between the places staff live and the sites, so the schedule can point out
-- when a closer team could take a job.
-- Safe to run more than once.

CREATE TABLE IF NOT EXISTS ws_places (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(150) NOT NULL,
  area VARCHAR(150) NULL DEFAULT NULL,
  kind ENUM('site','home','both') NOT NULL DEFAULT 'site',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  sort_order INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ws_places_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Drive minutes between two places. One row per pair, smaller id first.
CREATE TABLE IF NOT EXISTS ws_travel (
  place_a INT UNSIGNED NOT NULL,
  place_b INT UNSIGNED NOT NULL,
  minutes SMALLINT UNSIGNED NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (place_a, place_b)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Per HR employee: where they live (accommodation) and the short name used in
-- the message ("Jagath" for "Putta Jagath Putta Chinna Devanna").
CREATE TABLE IF NOT EXISTS ws_workers (
  employee_id INT NOT NULL,
  home_place_id INT UNSIGNED NULL DEFAULT NULL,
  short_name VARCHAR(60) NULL DEFAULT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (employee_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS ws_days (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  work_date DATE NOT NULL,
  greeting VARCHAR(255) NULL DEFAULT NULL,
  status ENUM('draft','sent') NOT NULL DEFAULT 'draft',
  sent_at DATETIME NULL DEFAULT NULL,
  created_by INT NULL DEFAULT NULL,
  updated_by INT NULL DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ws_days_date (work_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- One numbered site section of the day's message.
CREATE TABLE IF NOT EXISTS ws_blocks (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  day_id INT UNSIGNED NOT NULL,
  place_id INT UNSIGNED NULL DEFAULT NULL,
  site_name VARCHAR(150) NOT NULL,
  time_text VARCHAR(60) NULL DEFAULT NULL,
  notes TEXT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_ws_blocks_day (day_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- One line under a site: a team and its task ("Umer & Usman - 217, 320 ...").
CREATE TABLE IF NOT EXISTS ws_lines (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  block_id INT UNSIGNED NOT NULL,
  task VARCHAR(500) NULL DEFAULT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_ws_lines_block (block_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- A worker on a line: an HR employee, or a typed name (third party).
CREATE TABLE IF NOT EXISTS ws_line_workers (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  line_id INT UNSIGNED NOT NULL,
  employee_id INT NULL DEFAULT NULL,
  name VARCHAR(150) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_ws_line_workers_line (line_id),
  KEY idx_ws_line_workers_emp (employee_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Starting places (from the 31 Dec 2026 schedule). Edit them on the Setup page.
INSERT IGNORE INTO ws_places (name, area, kind, sort_order) VALUES
  ('JVC School Project', 'JVC', 'site', 10),
  ('Ayla Residence', 'JVC', 'site', 20),
  ('Park Place Building', 'Dubai Land', 'both', 30),
  ('Lootah Villa', 'Al Barsha', 'site', 40),
  ('Ladies'' Camp', 'Jebel Ali', 'site', 50),
  ('Male Camp', 'Jebel Ali', 'both', 60),
  ('Jebel Ali accommodation', 'Jebel Ali', 'home', 70);

-- Rough drive times to start with; correct them on the Setup page.
INSERT IGNORE INTO ws_travel (place_a, place_b, minutes)
SELECT LEAST(a.id, b.id), GREATEST(a.id, b.id), t.m
FROM (
  SELECT 'Jebel Ali accommodation' AS a, 'Ayla Residence' AS b, 10 AS m
  UNION ALL SELECT 'Jebel Ali accommodation', 'Park Place Building', 40
  UNION ALL SELECT 'Park Place Building', 'Ayla Residence', 30
) t
JOIN ws_places a ON a.name = t.a
JOIN ws_places b ON b.name = t.b;
