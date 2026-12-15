<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Система автоматического составления расписания</title>
    <style>
        :root { --primary: #2563eb; --success: #16a34a; --danger: #dc2626; --bg: #f1f5f9; --card: #ffffff; --border: #cbd5e1; --text: #0f172a; }
        * { box-sizing: border-box; }
        body { font-family: 'Segoe UI', system-ui, sans-serif; background: var(--bg); color: var(--text); margin: 0; padding: 20px; }
        .container { max-width: 1280px; margin: 0 auto; }
        .header { display: flex; justify-content: space-between; align-items: center; background: var(--card); padding: 18px 24px; border-radius: 12px; box-shadow: 0 2px 6px rgba(0,0,0,0.06); margin-bottom: 20px; flex-wrap: wrap; gap: 12px; }
        .status-pill { padding: 6px 14px; border-radius: 20px; font-weight: 700; font-size: 13px; }
        .status-draft { background: #fef3c7; color: #92400e; }
        .status-approved { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
        .btn { padding: 10px 16px; border: none; border-radius: 8px; cursor: pointer; font-weight: 600; font-size: 14px; }
        .btn-primary { background: var(--primary); color: white; }
        .btn-success { background: var(--success); color: white; }
        .btn-outline { background: white; border: 1px solid var(--border); color: var(--text); }
        .btn-danger { background: #fee2e2; color: var(--danger); }
        .btn-sm { padding: 6px 10px; font-size: 12px; }
        .card { background: var(--card); padding: 20px; border-radius: 12px; box-shadow: 0 2px 6px rgba(0,0,0,0.06); margin-bottom: 20px; }
        .quota-header { display: flex; justify-content: space-between; font-weight: 600; margin-bottom: 8px; }
        .progress-track { width: 100%; height: 14px; background: #e2e8f0; border-radius: 10px; overflow: hidden; }
        .progress-fill { height: 100%; background: var(--primary); transition: width 0.3s; }
        .progress-fill.full { background: var(--success); }
        .depts-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 14px; margin-top: 14px; }
        .dept-card { border: 1px solid var(--border); border-radius: 10px; padding: 14px; display: flex; flex-direction: column; background: #f8fafc; }
        .dept-card h4 { margin: 0 0 10px 0; font-size: 14px; color: #1d4ed8; min-height: 36px; }
        .drop-zone { border: 2px dashed #94a3b8; border-radius: 8px; padding: 14px 10px; text-align: center; background: white; color: #475569; font-size: 12px; cursor: pointer; margin-bottom: 10px; }
        .drop-zone.dragover { border-color: var(--primary); background: #eff6ff; color: #1d4ed8; }
        .req-list { list-style: none; padding: 0; margin: 0; font-size: 12px; max-height: 150px; overflow-y: auto; }
        .req-list li { padding: 5px 0; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; gap: 6px; }
        .toolbar { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin-bottom: 16px; }
        select { padding: 9px 12px; border: 1px solid var(--border); border-radius: 8px; font-size: 14px; font-weight: 600; }
        .days-tabs { display: flex; gap: 6px; border-bottom: 2px solid #e2e8f0; padding-bottom: 10px; margin-bottom: 16px; flex-wrap: wrap; }
        .day-btn { padding: 8px 16px; border: none; border-radius: 8px; background: #f1f5f9; font-weight: 600; cursor: pointer; color: #475569; }
        .day-btn.active { background: var(--primary); color: white; }
        .lesson-row { display: flex; justify-content: space-between; align-items: center; padding: 14px 16px; border: 1px solid var(--border); border-radius: 10px; margin-bottom: 10px; background: #fff; gap: 12px; flex-wrap: wrap; }
        .lesson-time { min-width: 135px; }
        .lesson-info { flex: 1; min-width: 220px; }
        .lesson-info h4 { margin: 0 0 4px 0; font-size: 15px; }
        .lesson-meta { font-size: 13px; color: #64748b; }
        .badge { padding: 4px 8px; border-radius: 6px; font-size: 11px; font-weight: 700; text-transform: uppercase; }
        .badge-lecture { background: #dbeafe; color: #1e40af; }
        .badge-lab { background: #ffedd5; color: #9a3412; }
        .badge-practice { background: #dcfce7; color: #166534; }
        .badge-self { background: #f3e8ff; color: #6b21a8; }
        .modal { display: none; position: fixed; inset: 0; background: rgba(15,23,42,0.55); align-items: center; justify-content: center; z-index: 100; }
        .modal.open { display: flex; }
        .modal-box { background: white; padding: 24px; border-radius: 12px; width: 440px; max-width: 95%; }
        .form-group { margin-bottom: 14px; }
        .form-group label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 5px; }
        .form-group select { width: 100%; }
    </style>
</head>
<body>
<div class="container">
    <div class="header">
        <div>
            <h1 style="margin:0; font-size:21px;">🎓 Конструктор учебного расписания</h1>
            <small style="color:#64748b;">5 кафедр • 5 групп • 6 учебных дней • Квота 1000 часов</small>
        </div>
        <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
            <span id="schedule-status-badge" class="status-pill status-draft">📝 Черновик</span>
            <button type="button" class="btn btn-outline btn-sm" id="btn-demo">📥 Заполнить демо (1000 ч.)</button>
            <button type="button" class="btn btn-outline btn-sm" id="btn-export">📊 Экспорт в Excel</button>
            <button type="button" class="btn btn-danger btn-sm" id="btn-reset">🗑️ Сброс</button>
        </div>
    </div>

    <div class="card">
        <div class="quota-header">
            <span>Семестровая нагрузка (5 кафедр):</span>
            <span><b id="hours-used">0</b> / <b id="hours-max">1000</b> акад. часов</span>
        </div>
        <div class="progress-track">
            <div class="progress-fill" id="hours-bar" style="width: 0%;"></div>
        </div>
        <div style="font-size:12px; color:#64748b; margin-top:6px;">
            Перетащите файл (<b>.xlsx, .docx, .doc, .csv, .txt</b>) в карточку кафедры. Формат строк: <i>Дисциплина | Преподаватель | Часы | Тип (Лекция/Лаб/Практика)</i>
        </div>
        <div class="depts-grid" id="depts-grid">Загрузка кафедр...</div>
    </div>

    <div class="card">
        <div class="toolbar">
            <label><b>Группа:</b></label>
            <select id="group-select"></select>
            <button type="button" class="btn btn-primary" id="btn-generate">⚡ Составить расписание</button>
            <button type="button" class="btn btn-success" id="btn-approve" style="margin-left:auto;">✅ Подтвердить и утвердить расписание</button>
        </div>

        <div class="days-tabs" id="days-tabs">
            <button type="button" class="day-btn active" data-day="1">Понедельник</button>
            <button type="button" class="day-btn" data-day="2">Вторник</button>
            <button type="button" class="day-btn" data-day="3">Среда</button>
            <button type="button" class="day-btn" data-day="4">Четверг</button>
            <button type="button" class="day-btn" data-day="5">Пятница</button>
            <button type="button" class="day-btn" data-day="6">Суббота</button>
        </div>

        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px;">
            <b id="current-day-title">Расписание на день</b>
            <button type="button" class="btn btn-outline btn-sm" id="btn-add-slot">+ Добавить пару в этот день</button>
        </div>

        <div id="schedule-container"></div>
    </div>
</div>

<div class="modal" id="edit-modal">
    <div class="modal-box">
        <h3 id="modal-title" style="margin-top:0;">Редактировать занятие</h3>
        <form id="slot-form">
            <input type="hidden" id="form-schedule-id">
            <div class="form-group">
                <label>День недели</label>
                <select id="form-day">
                    <option value="1">Понедельник</option>
                    <option value="2">Вторник</option>
                    <option value="3">Среда</option>
                    <option value="4">Четверг</option>
                    <option value="5">Пятница</option>
                    <option value="6">Суббота</option>
                </select>
            </div>
            <div class="form-group">
                <label>Номер пары</label>
                <select id="form-pair">
                    <option value="1">1 пара (09:00 – 10:30)</option>
                    <option value="2">2 пара (10:45 – 12:15)</option>
                    <option value="3">3 пара (12:30 – 14:00)</option>
                    <option value="4">4 пара (15:10 – 16:40)</option>
                    <option value="5">5 пара (16:55 – 18:25)</option>
                </select>
            </div>
            <div class="form-group">
                <label>Дисциплина и преподаватель</label>
                <select id="form-request"></select>
            </div>
            <div class="form-group">
                <label>Аудитория</label>
                <select id="form-room"></select>
            </div>
            <div id="form-error" style="color:#dc2626; font-size:13px; margin-bottom:10px;"></div>
            <div style="display:flex; justify-content:flex-end; gap:10px;">
                <button type="button" class="btn btn-outline" id="btn-cancel-modal">Отмена</button>
                <button type="submit" class="btn btn-primary">Сохранить</button>
            </div>
        </form>
    </div>
</div>

<script src="app.js?v=4"></script>
</body>
</html>
