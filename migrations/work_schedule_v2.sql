-- Daily Work Schedule v2: worker skills (who can do what), the skill a job needs,
-- and the link from a site to its project in Reem (for the manpower plan).
-- Safe to run more than once (MariaDB).

CREATE TABLE IF NOT EXISTS ws_skills (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(60) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  sort_order INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ws_skills_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS ws_worker_skills (
  employee_id INT NOT NULL,
  skill_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (employee_id, skill_id),
  KEY idx_ws_worker_skills_skill (skill_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- The skill a team line needs (optional).
ALTER TABLE ws_lines ADD COLUMN IF NOT EXISTS skill_id INT UNSIGNED NULL DEFAULT NULL AFTER task;

-- The Reem project a site belongs to (e.g. JVC School Project). Empty = not linked.
ALTER TABLE ws_places ADD COLUMN IF NOT EXISTS reem_project_id INT NULL DEFAULT NULL AFTER kind;

INSERT IGNORE INTO ws_skills (name, sort_order) VALUES
  ('AC', 10), ('Maintenance', 20), ('Plumbing', 30), ('Electrical', 40),
  ('Carpentry', 50), ('Steel fixing', 60), ('Mason', 70), ('Helper', 80),
  ('Cleaning', 90), ('Operator', 100), ('Driver', 110);

-- A first guess from the HR job title, only for people with no skills yet.
-- Check and correct it on the Setup page.
INSERT IGNORE INTO ws_worker_skills (employee_id, skill_id)
SELECT e.id, s.id
FROM employees e
JOIN ws_skills s ON (
     (s.name = 'AC'           AND (BINARY e.position_title LIKE 'AC %' OR BINARY e.position_title LIKE '% AC %' OR BINARY e.position_title LIKE '% AC' OR BINARY e.position_title = 'AC'))
  OR (s.name = 'Maintenance'  AND (e.position_title LIKE '%Technician%' OR e.position_title LIKE '%Maintenance%'))
  OR (s.name = 'Electrical'   AND e.position_title LIKE '%Electric%')
  OR (s.name = 'Plumbing'     AND e.position_title LIKE '%Plumb%')
  OR (s.name = 'Carpentry'    AND e.position_title LIKE '%Carpent%')
  OR (s.name = 'Steel fixing' AND e.position_title LIKE '%Steel%')
  OR (s.name = 'Mason'        AND (e.position_title LIKE '%Mason%' OR e.position_title LIKE '%Masson%'))
  OR (s.name = 'Helper'       AND (e.position_title LIKE '%Helper%' OR e.position_title LIKE 'Assistant%'))
  OR (s.name = 'Cleaning'     AND e.position_title LIKE '%Clean%')
  OR (s.name = 'Operator'     AND e.position_title LIKE '%Operator%')
  OR (s.name = 'Driver'       AND e.position_title LIKE '%Driver%')
)
WHERE e.status IN ('active','on_leave','notice_period')
  AND NOT EXISTS (SELECT 1 FROM ws_worker_skills x WHERE x.employee_id = e.id);
