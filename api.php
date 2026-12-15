<?php
header("Content-Type: application/json; charset=utf-8");

// --- НАСТРОЙКИ ПОДКЛЮЧЕНИЯ К БД ---
// Если запущено в Docker — возьмёт адрес 'db' из настроек контейнера, если на Windows — 'localhost'
$host = getenv('DB_HOST') ?: 'localhost';
$db   = getenv('DB_NAME') ?: 'smart_schedule';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASS') !== false ? getenv('DB_PASS') : '';


try {
    $pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Ошибка БД: ' . $e->getMessage()]);
    exit;
}

$action = $_GET['action'] ?? '';
$MAX_SEMESTER_HOURS = 1000;

// 1. ПОЛУЧЕНИЕ ВСЕГО СОСТОЯНИЯ СИСТЕМЫ
if ($action === 'state') {
    $depts = $pdo->query("SELECT * FROM departments ORDER BY dept_id")->fetchAll();
    foreach ($depts as &$d) {
        $st = $pdo->prepare("SELECT * FROM course_requests WHERE dept_id = ? ORDER BY request_id DESC");
        $st->execute([$d['dept_id']]);
        $d['requests'] = $st->fetchAll();
    }

    $groups = $pdo->query("SELECT * FROM `groups` ORDER BY group_id")->fetchAll();
    $rooms  = $pdo->query("SELECT * FROM rooms ORDER BY room_id")->fetchAll();
    $totalHours = (int)$pdo->query("SELECT COALESCE(SUM(hours), 0) FROM course_requests")->fetchColumn();
    
    $meta = [];
    foreach ($pdo->query("SELECT * FROM system_meta") as $m) {
        $meta[$m['meta_key']] = $m['meta_value'];
    }

    $schedule = $pdo->query("
        SELECT s.*, g.group_name, r.room_name, d.dept_name
        FROM schedule s
        JOIN `groups` g ON s.group_id = g.group_id
        JOIN rooms r ON s.room_id = r.room_id
        JOIN course_requests cr ON s.request_id = cr.request_id
        JOIN departments d ON cr.dept_id = d.dept_id
        ORDER BY s.day_of_week ASC, s.pair_number ASC
    ")->fetchAll();

    echo json_encode([
        'departments' => $depts,
        'groups' => $groups,
        'rooms' => $rooms,
        'totalHours' => $totalHours,
        'maxHours' => $MAX_SEMESTER_HOURS,
        'meta' => $meta,
        'schedule' => $schedule
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// 2. СЕРВЕРНЫЙ ПАРСЕР ДЛЯ СТАРЫХ .DOC ФАЙЛОВ
if ($action === 'parse_doc' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_FILES['file']['tmp_name'])) {
        echo json_encode(['status' => 'error', 'message' => 'Файл не получен']);
        exit;
    }
    $content = file_get_contents($_FILES['file']['tmp_name']);
    // Извлекаем читаемый текст UTF-16LE или Windows-1251 из бинарного .doc
    $text = mb_convert_encoding($content, 'UTF-8', 'UTF-16LE');
    preg_match_all('/[А-Яа-яЁёA-Za-z0-9\s\.\-\|\;\:\(\)]{8,}/u', $text, $matches);
    $lines = [];
    foreach ($matches[0] as $line) {
        $clean = trim(preg_replace('/\s+/', ' ', $line));
        if (mb_strlen($clean) > 6 && (str_contains($clean, '|') || str_contains($clean, ';') || str_contains($clean, '-'))) {
            $lines[] = $clean;
        }
    }
    echo json_encode(['status' => 'ok', 'lines' => array_values(array_unique($lines))], JSON_UNESCAPED_UNICODE);
    exit;
}

// 3. ИМПОРТ ЗАЯВОК КАФЕДРЫ С ПРОВЕРКОЙ ЛИМИТА 1000 ЧАСОВ
if ($action === 'import' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);
    $deptId = (int)($data['dept_id'] ?? 0);
    $items  = $data['items'] ?? [];

    $currentHours = (int)$pdo->query("SELECT COALESCE(SUM(hours), 0) FROM course_requests")->fetchColumn();
    $incomingHours = 0;
    foreach ($items as $it) $incomingHours += max(2, (int)($it['hours'] ?? 36));

    if ($currentHours + $incomingHours > $MAX_SEMESTER_HOURS) {
        $left = max(0, $MAX_SEMESTER_HOURS - $currentHours);
        echo json_encode([
            'status' => 'error',
            'message' => "Превышен лимит 1000 ч.! Доступно: {$left} ч., в файле: {$incomingHours} ч."
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $ins = $pdo->prepare("INSERT INTO course_requests (dept_id, discipline_name, teacher_name, hours, class_type) VALUES (?, ?, ?, ?, ?)");
    $count = 0;
    foreach ($items as $it) {
        $title = trim($it['title'] ?? '');
        $teacher = trim($it['teacher'] ?? '');
        $hours = max(2, (int)($it['hours'] ?? 36));
        $rawType = mb_strtolower(trim($it['type'] ?? ''));

        if (!$title || !$teacher) continue;

        $type = 'practice';
        if (str_contains($rawType, 'лаб')) $type = 'lab';
        elseif (str_contains($rawType, 'лек') || $hours >= 44) $type = 'lecture';

        $ins->execute([$deptId, $title, $teacher, $hours, $type]);
        $count++;
    }

    // Сбрасываем статус утверждения на черновик при изменении входных данных
    $pdo->exec("UPDATE system_meta SET meta_value = 'draft' WHERE meta_key = 'schedule_status'");
    echo json_encode(['status' => 'ok', 'added' => $count], JSON_UNESCAPED_UNICODE);
    exit;
}

// 4. АВТОМАТИЧЕСКОЕ СОСТАВЛЕНИЕ РАСПИСАНИЯ (6 ДНЕЙ, 5 ГРУПП, 5 ПАР)
if ($action === 'generate') {
    $pdo->exec("DELETE FROM schedule");
    $pdo->exec("UPDATE system_meta SET meta_value = 'draft' WHERE meta_key = 'schedule_status'");

    $groups   = $pdo->query("SELECT * FROM `groups` ORDER BY group_id")->fetchAll();
    $rooms    = $pdo->query("SELECT * FROM rooms ORDER BY room_id")->fetchAll();
    $requests = $pdo->query("SELECT * FROM course_requests ORDER BY FIELD(class_type, 'lecture', 'lab', 'practice'), hours DESC")->fetchAll();

    if (!$requests) {
        echo json_encode(['status' => 'error', 'message' => 'Нет ни одной заявки от кафедр! Загрузите файлы или демо-данные.']);
        exit;
    }

    $busyGroup   = []; // [group_id][day][pair]
    $busyTeacher = []; // [teacher_name][day][pair]
    $busyRoom    = []; // [room_id][day][pair]
    $groupDayLoad = []; // [group_id][day] -> кол-во аудиторных пар в день (макс 4)

    $ins = $pdo->prepare("
        INSERT INTO schedule (request_id, group_id, room_id, teacher_name, discipline_name, class_type, day_of_week, pair_number)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $placedTotal = 0;
    $firstReqId = $requests[0]['request_id'];

    foreach ($groups as $gIdx => $grp) {
        $gid = $grp['group_id'];
        $dayOffset = $gIdx;

        // 1. Расставляем обычные занятия на 1–4 пары
        foreach ($requests as $req) {
            $pairsPerWeek = max(1, (int)round(($req['hours'] / 2) / 18));

            for ($pCount = 0; $pCount < $pairsPerWeek; $pCount++) {
                $placed = false;

                for ($attempt = 0; $attempt < 6 && !$placed; $attempt++) {
                    $day = (($dayOffset + $attempt) % 6) + 1;
                    if (($groupDayLoad[$gid][$day] ?? 0) >= 4) continue;

                    for ($pair = 1; $pair <= 4; $pair++) {
                        if (!empty($busyGroup[$gid][$day][$pair])) continue;
                        if (!empty($busyTeacher[$req['teacher_name']][$day][$pair])) continue;

                        $chosenRoom = null;
                        foreach ($rooms as $rm) {
                            if ($rm['capacity'] < $grp['student_count']) continue;
                            if ($req['class_type'] === 'lab' && $rm['room_type'] !== 'lab') continue;
                            if (!empty($busyRoom[$rm['room_id']][$day][$pair])) continue;
                            $chosenRoom = $rm['room_id'];
                            break;
                        }

                        if ($chosenRoom) {
                            $ins->execute([
                                $req['request_id'], $gid, $chosenRoom,
                                $req['teacher_name'], $req['discipline_name'],
                                $req['class_type'], $day, $pair
                            ]);
                            $busyGroup[$gid][$day][$pair] = true;
                            $busyTeacher[$req['teacher_name']][$day][$pair] = true;
                            $busyRoom[$chosenRoom][$day][$pair] = true;
                            $groupDayLoad[$gid][$day] = ($groupDayLoad[$gid][$day] ?? 0) + 1;

                            $placed = true;
                            $placedTotal++;
                            $dayOffset++;
                            break;
                        }
                    }
                }
            }
        } // <--- КОНЕЦ ЦИКЛА ПО ЗАЯВКАМ (1–4 ПАРЫ)

                // 2. Добавляем 5-ю пару (Самостоятельная подготовка на разных кафедрах)
        // Собираем по одной заявке от каждой кафедры, чтобы чередовать кафедры
        $deptRequests = [];
        foreach ($requests as $r) {
            if (!isset($deptRequests[$r['dept_id']])) {
                $deptRequests[$r['dept_id']] = $r['request_id'];
            }
        }
        $deptReqPool = array_values($deptRequests);
        $poolCount = count($deptReqPool);

        for ($day = 1; $day <= 6; $day++) {
            $chosenSelfRoom = null;
            foreach ($rooms as $rm) {
                if ($rm['capacity'] < $grp['student_count']) continue;
                if (!empty($busyRoom[$rm['room_id']][$day][5])) continue;
                $chosenSelfRoom = $rm['room_id'];
                break;
            }

            if ($chosenSelfRoom && $poolCount > 0) {
                // Выбираем очередную кафедру со сдвигом по группе и дню недели
                $reqForDept = $deptReqPool[($gIdx + $day - 1) % $poolCount];

                $ins->execute([
                    $reqForDept, $gid, $chosenSelfRoom,
                    'Самоподготовка (' . $grp['group_name'] . ')',
                    'Самостоятельная подготовка',
                    'self', $day, 5
                ]);
                $busyRoom[$chosenSelfRoom][$day][5] = true;
                $placedTotal++;
            }
        }


    } // <--- КОНЕЦ ЦИКЛА ПО ГРУППАМ

    echo json_encode(['status' => 'ok', 'placed' => $placedTotal], JSON_UNESCAPED_UNICODE);
    exit;
}


// 5. РУЧНОЕ РЕДАКТИРОВАНИЕ / ДОБАВЛЕНИЕ ПАРЫ В КОНКРЕТНЫЙ ДЕНЬ
if ($action === 'save_slot' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $d = json_decode(file_get_contents('php://input'), true);
    $schedId = !empty($d['schedule_id']) ? (int)$d['schedule_id'] : null;
    $reqId   = (int)$d['request_id'];
    $gid     = (int)$d['group_id'];
    $roomId  = (int)$d['room_id'];
    $day     = (int)$d['day_of_week'];
    $pair    = (int)$d['pair_number'];

    $req = $pdo->prepare("SELECT * FROM course_requests WHERE request_id = ?");
    $req->execute([$reqId]);
    $reqRow = $req->fetch();
    if (!$reqRow) {
        echo json_encode(['status' => 'error', 'message' => 'Заявка не найдена']);
        exit;
    }

    // Если редактируем существующую запись — временно сохраняем её данные для отката при коллизии
    $oldRow = null;
    if ($schedId) {
        $st = $pdo->prepare("SELECT * FROM schedule WHERE schedule_id = ?");
        $st->execute([$schedId]);
        $oldRow = $st->fetch();
        $pdo->prepare("DELETE FROM schedule WHERE schedule_id = ?")->execute([$schedId]);
    }

    try {
        $ins = $pdo->prepare("
            INSERT INTO schedule (request_id, group_id, room_id, teacher_name, discipline_name, class_type, day_of_week, pair_number)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $ins->execute([
            $reqId, $gid, $roomId,
$reqRow['teacher_name'], $reqRow['discipline_name'],
$reqRow['class_type'], $day, $pair
]);
$pdo->exec("UPDATE system_meta SET meta_value = 'draft' WHERE meta_key = 'schedule_status'");
echo json_encode(['status' => 'ok']);
} catch (PDOException $e) {
// Откатываем старую запись, если новая вызвала конфликт
if ($oldRow) {
$pdo->prepare("
INSERT INTO schedule (schedule_id, request_id, group_id, room_id, teacher_name, discipline_name, class_type, day_of_week, pair_number)
VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
")->execute([
$oldRow['schedule_id'], $oldRow['request_id'], $oldRow['group_id'], $oldRow['room_id'],
$oldRow['teacher_name'], $oldRow['discipline_name'], $oldRow['class_type'],
$oldRow['day_of_week'], $oldRow['pair_number']
]);
}
$msg = $e->getMessage();
$reason = 'Обнаружена коллизия в расписании!';
if (str_contains($msg, 'uk_group_time'))   $reason = 'У этой группы уже назначена другая пара в это время!';
if (str_contains($msg, 'uk_room_time'))    $reason = 'Эта аудитория уже занята другой группой в это время!';
if (str_contains($msg, 'uk_teacher_time')) $reason = 'Преподаватель ' . $reqRow['teacher_name'] . ' уже ведёт пару в это время!';
echo json_encode(['status' => 'error', 'message' => $reason], JSON_UNESCAPED_UNICODE);
}
exit;
}
// 6. УДАЛЕНИЕ ПАРЫ
if ($action === 'delete_slot' && $_SERVER['REQUEST_METHOD'] === 'POST') {
$d = json_decode(file_get_contents('php://input'), true);
$pdo->prepare("DELETE FROM schedule WHERE schedule_id = ?")->execute([(int)$d['schedule_id']]);
$pdo->exec("UPDATE system_meta SET meta_value = 'draft' WHERE meta_key = 'schedule_status'");
echo json_encode(['status' => 'ok']);
exit;
}
// 7. ПОДТВЕРЖДЕНИЕ (УТВЕРЖДЕНИЕ) РАСПИСАНИЯ
if ($action === 'approve' && $_SERVER['REQUEST_METHOD'] === 'POST') {
$count = (int)$pdo->query("SELECT COUNT(*) FROM schedule")->fetchColumn();
if ($count === 0) {
echo json_encode(['status' => 'error', 'message' => 'Нельзя утвердить пустое расписание!']);
exit;
}
$now = date('d.m.Y H:i');
$pdo->exec("UPDATE system_meta SET meta_value = 'approved' WHERE meta_key = 'schedule_status'");
$st = $pdo->prepare("UPDATE system_meta SET meta_value = ? WHERE meta_key = 'approved_at'");
$st->execute([$now]);
echo json_encode(['status' => 'ok', 'approved_at' => $now], JSON_UNESCAPED_UNICODE);
exit;
}
// 8. ПОЛНЫЙ СБРОС БД (ДЛЯ НОВОГО СЕМЕСТРА)
if ($action === 'reset' && $_SERVER['REQUEST_METHOD'] === 'POST') {
$pdo->exec("DELETE FROM schedule");
$pdo->exec("DELETE FROM course_requests");
$pdo->exec("UPDATE system_meta SET meta_value = 'draft' WHERE meta_key = 'schedule_status'");
$pdo->exec("UPDATE system_meta SET meta_value = '' WHERE meta_key = 'approved_at'");
echo json_encode(['status' => 'ok']);
exit;
}
// 9. БЫСТРОЕ ЗАПОЛНЕНИЕ ДЕМО-ДАННЫМИ (РОВНО 1000 ЧАСОВ НА 5 КАФЕДР)
if ($action === 'seed_demo' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo->exec("DELETE FROM schedule");
    $pdo->exec("DELETE FROM course_requests");
    $pdo->exec("UPDATE system_meta SET meta_value = 'draft' WHERE meta_key = 'schedule_status'");
    $pdo->exec("UPDATE system_meta SET meta_value = '' WHERE meta_key = 'approved_at'");

    $depts = $pdo->query("SELECT dept_id FROM departments ORDER BY dept_id LIMIT 5")->fetchAll(PDO::FETCH_COLUMN);
    if (count($depts) < 5) {
        echo json_encode(['status' => 'error', 'message' => 'В таблице departments меньше 5 кафедр. Импортируйте database.sql!'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $demo = [
        [['Основы инф. безопасности', 'Иванов И.И.', 80, 'lecture'], ['Криптография', 'Петров П.П.', 60, 'lab'], ['Защита сетей', 'Сидоров С.С.', 60, 'lab']],
        [['Алгоритмы и структуры', 'Смирнова А.С.', 80, 'lecture'], ['Базы данных SQL', 'Кузнецов А.Д.', 60, 'lab'], ['Веб-разработка', 'Волкова М.И.', 60, 'lab']],
        [['Архитектура ЭВМ', 'Соколов Д.В.', 80, 'lecture'], ['Операционные системы', 'Морозова Е.П.', 60, 'lab'], ['Администрирование Linux', 'Новиков А.О.', 60, 'practice']],
        [['Математический анализ', 'Федорова О.Н.', 80, 'lecture'], ['Дискретная математика', 'Лебедев А.Г.', 60, 'practice'], ['Теория вероятностей', 'Орлов М.Д.', 60, 'practice']],
        [['Правовое регулирование ИБ', 'Козлов П.С.', 80, 'lecture'], ['Иностранный язык в ИТ', 'Белова О.А.', 60, 'practice'], ['Экономика и управление', 'Зайцев А.Н.', 60, 'practice']]
    ];

    $ins = $pdo->prepare("INSERT INTO course_requests (dept_id, discipline_name, teacher_name, hours, class_type) VALUES (?, ?, ?, ?, ?)");
    foreach ($depts as $idx => $deptId) {
        foreach ($demo[$idx] as $row) {
            $ins->execute([$deptId, $row[0], $row[1], $row[2], $row[3]]);
        }
    }

    echo json_encode(['status' => 'ok', 'message' => 'Загружено 15 дисциплин (ровно 1000 часов) для 5 кафедр!'], JSON_UNESCAPED_UNICODE);
    exit;
}
// 10. ПРИЁМ РАПОРТА ПРЕПОДАВАТЕЛЯ ОТ ЛОКАЛЬНОГО ИИ-АГЕНТА (GIGACHAT)
if ($action === 'ai_report' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);
    // Сюда ваш локальный GigaChat (Ollama) присылает распознанный JSON из текста рапорта:
    // {"dept_id": 1, "discipline": "...", "teacher": "...", "hours": 36, "type": "lecture"}
    $ins = $pdo->prepare("INSERT INTO course_requests (dept_id, discipline_name, teacher_name, hours, class_type) VALUES (?, ?, ?, ?, ?)");
    $ins->execute([
        (int)($data['dept_id'] ?? 1),
        trim($data['discipline'] ?? 'Дисциплина из рапорта'),
        trim($data['teacher'] ?? 'Преподаватель'),
        (int)($data['hours'] ?? 16),
        $data['type'] ?? 'practice'
    ]);
    echo json_encode(['status' => 'ok', 'message' => 'Рапорт обработан ИИ и внесён в БД!'], JSON_UNESCAPED_UNICODE);
    exit;
}

?>