-- Daily Planner: database and table setup.
-- Run once in phpMyAdmin (SQL tab) or with: mysql -u root < setup.sql

CREATE DATABASE IF NOT EXISTS todo
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE todo;

CREATE TABLE IF NOT EXISTS tasks (
  id        INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  title     VARCHAR(255) NOT NULL,
  task_date DATE         NOT NULL,
  task_time TIME         NULL DEFAULT NULL,
  is_done   BOOLEAN      NOT NULL DEFAULT FALSE,
  INDEX idx_task_date (task_date)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci;
