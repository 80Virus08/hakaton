Для полноценной работы данной помойки надо:
1. Скачать OSPanel (БД должны будут подключиться самостоятельно, но на всякий случай я вылажу сюда sql-промпт)

CREATE DATABASE IF NOT EXISTS smart_schedule CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE smart_schedule;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS schedule, course_requests, `groups`, rooms, departments, system_meta;
SET FOREIGN_KEY_CHECKS = 1;

-- Метаданные (статус утверждения расписания)
CREATE TABLE system_meta (
    meta_key VARCHAR(50) PRIMARY KEY,
    meta_value VARCHAR(255) NOT NULL
) ENGINE=InnoDB;
INSERT INTO system_meta VALUES ('schedule_status', 'draft'), ('approved_at', '');

-- 1. 5 Кафедр
CREATE TABLE departments (
    dept_id INT AUTO_INCREMENT PRIMARY KEY,
    dept_name VARCHAR(255) NOT NULL
) ENGINE=InnoDB;

INSERT INTO departments (dept_name) VALUES
('1. Кафедра информационной безопасности'),
('2. Кафедра программирования и алгоритмов'),
('3. Кафедра сетевых технологий'),
('4. Кафедра высшей математики'),
('5. Кафедра гуманитарных и правовых дисциплин');

-- 2. 5 Учебных групп
CREATE TABLE `groups` (
    group_id INT AUTO_INCREMENT PRIMARY KEY,
    group_name VARCHAR(50) NOT NULL UNIQUE,
    student_count INT DEFAULT 25
) ENGINE=InnoDB;

INSERT INTO `groups` (group_name, student_count) VALUES
('ИБ-101', 25),
('ИБ-102', 24),
('ПИ-201', 28),
('СТ-301', 22),
('КБ-401', 26);

-- 3. Аудиторный фонд
CREATE TABLE rooms (
    room_id INT AUTO_INCREMENT PRIMARY KEY,
    room_name VARCHAR(100) NOT NULL UNIQUE,
    room_type ENUM('lecture', 'lab', 'practice') NOT NULL,
    capacity INT NOT NULL
) ENGINE=InnoDB;

INSERT INTO rooms (room_name, room_type, capacity) VALUES
('Ауд. 101 (Лекционный зал)', 'lecture', 60),
('Ауд. 102 (Лекционный зал)', 'lecture', 60),
('Комп. класс 305а', 'lab', 30),
('Комп. класс 305б', 'lab', 30),
('Комп. класс 306', 'lab', 30),
('Ауд. 204', 'practice', 35),
('Ауд. 208', 'practice', 35),
('Ауд. 412', 'practice', 35);

-- 4. Заявки от кафедр (лимит 1000 часов на семестр)
CREATE TABLE course_requests (
    request_id INT AUTO_INCREMENT PRIMARY KEY,
    dept_id INT NOT NULL,
    discipline_name VARCHAR(255) NOT NULL,
    teacher_name VARCHAR(255) NOT NULL,
    hours INT NOT NULL,
    class_type ENUM('lecture', 'lab', 'practice') NOT NULL DEFAULT 'practice',
    FOREIGN KEY (dept_id) REFERENCES departments(dept_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 5. Итоговое расписание (6 дней: 1=Пн .. 6=Сб, 4 пары в день)
CREATE TABLE schedule (
    schedule_id INT AUTO_INCREMENT PRIMARY KEY,
    request_id INT NOT NULL,
    group_id INT NOT NULL,
    room_id INT NOT NULL,
    teacher_name VARCHAR(255) NOT NULL,
    discipline_name VARCHAR(255) NOT NULL,
    class_type ENUM('lecture', 'lab', 'practice') NOT NULL,
    day_of_week TINYINT NOT NULL COMMENT '1=Пн ... 6=Сб',
    pair_number TINYINT NOT NULL COMMENT '1..4',
    FOREIGN KEY (request_id) REFERENCES course_requests(request_id) ON DELETE CASCADE,
    FOREIGN KEY (group_id) REFERENCES `groups`(group_id) ON DELETE CASCADE,
    FOREIGN KEY (room_id) REFERENCES rooms(room_id) ON DELETE RESTRICT,
    -- Жёсткая защита от любых коллизий на уровне СУБД:
    UNIQUE KEY uk_group_time (group_id, day_of_week, pair_number),
    UNIQUE KEY uk_room_time (room_id, day_of_week, pair_number),
    UNIQUE KEY uk_teacher_time (teacher_name, day_of_week, pair_number)
) ENGINE=InnoDB;

2. После скачавания OSPanel закидываем папку с веб-приложением и уже созданной и подключенной БД в путь: domains/localhost (этот путь находится в самой папке OSPanel)
3. Запускаем OSPanel
4. Открываем веб-приложение
5. Наслаждаемся помойкой