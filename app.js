const PAIR_TIMES = { 1: "09:00 – 10:30", 2: "10:45 – 12:15", 3: "12:30 – 14:00", 4: "15:10 – 16:40", 5: "16:55 - 18:25" };
const DAY_NAMES = { 1: "Понедельник", 2: "Вторник", 3: "Среда", 4: "Четверг", 5: "Пятница", 6: "Суббота" };
const TYPE_NAMES = { lecture: "Лекция", lab: "Лабораторная", practice: "Практика", self: "Сампо" };

let appState = null;
let activeGroupId = null;
let activeDay = 1;

async function extractZipXml(buffer) {
    const view = new DataView(buffer);
    const bytes = new Uint8Array(buffer);
    const dec = new TextDecoder("utf-8");
    const files = {};
    let offset = 0;

    while (offset + 30 < bytes.length) {
        if (view.getUint32(offset, true) !== 0x04034b50) break;
        const comp = view.getUint16(offset + 8, true);
        const compSize = view.getUint32(offset + 18, true);
        const nameLen = view.getUint16(offset + 26, true);
        const extraLen = view.getUint16(offset + 28, true);
        const name = dec.decode(bytes.subarray(offset + 30, offset + 30 + nameLen));
        const start = offset + 30 + nameLen + extraLen;
        const chunk = bytes.subarray(start, start + compSize);

        if (name.endsWith(".xml")) {
            if (comp === 0) files[name] = dec.decode(chunk);
            else if (comp === 8 && typeof DecompressionStream !== "undefined") {
                const ds = new DecompressionStream("deflate-raw");
                const w = ds.writable.getWriter();
                w.write(chunk);
                w.close();
                files[name] = dec.decode(await new Response(ds.readable).arrayBuffer());
            }
        }
        offset = start + compSize;
    }
    return files;
}

function parseLineToObj(cols) {
    if (!cols || cols.length < 2 || !cols[0]) return null;
    if (/дисциплин|кафедра|предмет/i.test(String(cols[0]))) return null;
    return {
        title: String(cols[0]).trim(),
        teacher: String(cols[1] || "Преподаватель").trim(),
        hours: parseInt(cols[2], 10) || 40,
        type: String(cols[3] || "").trim()
    };
}

async function parseDroppedFile(file) {
    const ext = file.name.split(".").pop().toLowerCase();
    const items = [];

    if (ext === "doc") {
        const fd = new FormData();
        fd.append("file", file);
        const res = await fetch("api.php?action=parse_doc", { method: "POST", body: fd });
        const data = await res.json();
        if (data.status === "ok" && Array.isArray(data.lines)) {
            data.lines.forEach(line => {
                const obj = parseLineToObj(line.split(/[;|—–\-]+/));
                if (obj) items.push(obj);
            });
        }
        return items;
    }

    if (ext === "csv" || ext === "txt") {
        const text = await file.text();
        text.split(/\r?\n/).forEach(line => {
            const obj = parseLineToObj(line.split(/[;|—–]+/));
            if (obj) items.push(obj);
        });
        return items;
    }

    const xml = await extractZipXml(await file.arrayBuffer());
    const parser = new DOMParser();

    if (ext === "docx" && xml["word/document.xml"]) {
        const doc = parser.parseFromString(xml["word/document.xml"], "application/xml");
        Array.from(doc.getElementsByTagName("w:p")).forEach(p => {
            const txt = Array.from(p.getElementsByTagName("w:t")).map(t => t.textContent).join("").trim();
            const obj = parseLineToObj(txt.split(/[;|—–\-]+/));
            if (obj) items.push(obj);
        });
    } else if (ext === "xlsx" && xml["xl/worksheets/sheet1.xml"]) {
        const strings = [];
        if (xml["xl/sharedStrings.xml"]) {
            const ss = parser.parseFromString(xml["xl/sharedStrings.xml"], "application/xml");
            Array.from(ss.getElementsByTagName("si")).forEach(si => {
                strings.push(Array.from(si.getElementsByTagName("t")).map(t => t.textContent).join(""));
            });
        }
        const sheet = parser.parseFromString(xml["xl/worksheets/sheet1.xml"], "application/xml");
        Array.from(sheet.getElementsByTagName("row")).forEach(r => {
            const cells = Array.from(r.getElementsByTagName("c")).map(c => {
                const t = c.getAttribute("t");
                const v = c.getElementsByTagName("v")[0];
                if (!v) return "";
                return t === "s" ? (strings[Number(v.textContent)] || "") : v.textContent;
            });
            const obj = parseLineToObj(cells);
            if (obj) items.push(obj);
        });
    }
    return items;
}

async function handleFileUpload(deptId, file) {
    if (!file) return;
    try {
        const items = await parseDroppedFile(file);
        if (items.length === 0) {
            alert("Не удалось найти строки. Формат: Дисциплина | Преподаватель | Часы | Тип");
            return;
        }
        const res = await fetch("api.php?action=import", {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({ dept_id: deptId, items: items })
        });
        const ans = await res.json();
        if (ans.status === "ok") await loadState();
        else alert("❌ " + ans.message);
    } catch (e) {
        alert("Ошибка файла: " + e.message);
    }
}
async function loadState() {
    try {
        const res = await fetch("api.php?action=state");
        appState = await res.json();
    } catch (e) {
        document.getElementById("depts-grid").innerHTML = "<div style='color:red;'>Ошибка связи с api.php</div>";
        return;
    }

    if (!activeGroupId && appState.groups.length > 0) {
        activeGroupId = Number(appState.groups[0].group_id);
    }

    const badge = document.getElementById("schedule-status-badge");
    if (appState.meta.schedule_status === "approved") {
        badge.className = "status-pill status-approved";
        badge.textContent = "✅ Утверждено (" + appState.meta.approved_at + ")";
    } else {
        badge.className = "status-pill status-draft";
        badge.textContent = "📝 Черновик (требует подтверждения)";
    }

    document.getElementById("hours-used").textContent = appState.totalHours;
    document.getElementById("hours-max").textContent = appState.maxHours;
    const pct = Math.min(100, (appState.totalHours / appState.maxHours) * 100);
    const bar = document.getElementById("hours-bar");
    bar.style.width = pct + "%";
    bar.classList.toggle("full", appState.totalHours >= appState.maxHours);

    renderGroups();
    renderDepartments();
    renderScheduleDay();
}

function renderGroups() {
    const sel = document.getElementById("group-select");
    sel.innerHTML = appState.groups.map(g =>
        `<option value="${g.group_id}" ${Number(g.group_id) === activeGroupId ? "selected" : ""}>Группа ${g.group_name} (${g.student_count} студ.)</option>`
    ).join("");
}

function renderDepartments() {
    const grid = document.getElementById("depts-grid");
    grid.innerHTML = "";

    appState.departments.forEach(d => {
        const deptHours = d.requests.reduce((sum, r) => sum + Number(r.hours), 0);
        const card = document.createElement("div");
        card.className = "dept-card";
        card.innerHTML = `
            <h4>${d.dept_name} <span style="color:#64748b; font-weight:normal;">(${deptHours} ч.)</span></h4>
            <div class="drop-zone">📥 Перетащите файл сюда<br>или <u>выберите на ПК</u><input type="file" accept=".xlsx,.docx,.doc,.csv,.txt" hidden></div>
            <ul class="req-list">
                ${d.requests.map(r => `<li><span><b>${r.discipline_name}</b> (${r.teacher_name})</span><span>${r.hours}ч.</span></li>`).join("") || "<li style='color:#94a3b8;'>Нет дисциплин</li>"}
            </ul>
        `;

        const zone = card.querySelector(".drop-zone");
        const input = card.querySelector("input");
        zone.addEventListener("click", () => input.click());
        input.addEventListener("change", e => handleFileUpload(d.dept_id, e.target.files[0]));
        zone.addEventListener("dragover", e => { e.preventDefault(); zone.classList.add("dragover"); });
        zone.addEventListener("dragleave", () => zone.classList.remove("dragover"));
        zone.addEventListener("drop", e => {
            e.preventDefault();
            zone.classList.remove("dragover");
            if (e.dataTransfer.files.length > 0) handleFileUpload(d.dept_id, e.dataTransfer.files[0]);
        });
        grid.appendChild(card);
    });
}

function renderScheduleDay() {
    const grp = appState.groups.find(g => Number(g.group_id) === activeGroupId);
    document.getElementById("current-day-title").textContent = `Группа ${grp ? grp.group_name : ""} • ${DAY_NAMES[activeDay]}`;
    const list = document.getElementById("schedule-container");
    const daySlots = appState.schedule.filter(s => Number(s.group_id) === activeGroupId && Number(s.day_of_week) === activeDay);

    if (daySlots.length === 0) {
        list.innerHTML = `<div style="text-align:center; padding:24px; color:#94a3b8; border:1px dashed #cbd5e1; border-radius:8px;">В этот день занятий нет</div>`;
        return;
    }

    list.innerHTML = daySlots.map(s => `
        <div class="lesson-row">
            <div class="lesson-time"><div style="font-size:12px; color:#64748b;">${s.pair_number} пара</div><b>${PAIR_TIMES[s.pair_number]}</b></div>
            <div class="lesson-info"><h4>${s.discipline_name}</h4><div class="lesson-meta">👨‍🏫 ${s.teacher_name} • 🚪 ${s.room_name} • 🏛️ ${s.dept_name}</div></div>
            <div style="display:flex; align-items:center; gap:8px;">
                <span class="badge badge-${s.class_type}">${TYPE_NAMES[s.class_type]}</span>
                <button type="button" class="btn btn-outline btn-sm" onclick="openEditModal(${s.schedule_id})">✎ Изменить</button>
                <button type="button" class="btn btn-danger btn-sm" onclick="deleteSlot(${s.schedule_id})">✕</button>
            </div>
        </div>
    `).join("");
}
function openEditModal(scheduleId) {
    document.getElementById("form-error").textContent = "";
    document.getElementById("form-schedule-id").value = scheduleId || "";
    document.getElementById("modal-title").textContent = scheduleId ? "Редактировать пару" : "Добавить пару в день";

    const reqSel = document.getElementById("form-request");
    reqSel.innerHTML = "";
    appState.departments.forEach(d => {
        d.requests.forEach(r => {
            reqSel.innerHTML += `<option value="${r.request_id}">${r.discipline_name} — ${r.teacher_name}</option>`;
        });
    });

    if (reqSel.options.length === 0) {
        alert("Сначала загрузите заявки кафедр или нажмите «Заполнить демо»!");
        return;
    }

    document.getElementById("form-room").innerHTML = appState.rooms.map(r =>
        `<option value="${r.room_id}">${r.room_name} (мест: ${r.capacity})</option>`
    ).join("");

    if (scheduleId) {
        const slot = appState.schedule.find(s => Number(s.schedule_id) === Number(scheduleId));
        document.getElementById("form-day").value = slot.day_of_week;
        document.getElementById("form-pair").value = slot.pair_number;
        reqSel.value = slot.request_id;
        document.getElementById("form-room").value = slot.room_id;
    } else {
        document.getElementById("form-day").value = activeDay;
        document.getElementById("form-pair").value = 1;
    }
    document.getElementById("edit-modal").classList.add("open");
}

function closeModal() {
    document.getElementById("edit-modal").classList.remove("open");
}

async function deleteSlot(id) {
    if (!confirm("Удалить эту пару из расписания?")) return;
    await fetch("api.php?action=delete_slot", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ schedule_id: id })
    });
    await loadState();
}

document.getElementById("btn-cancel-modal").addEventListener("click", closeModal);
document.getElementById("btn-add-slot").addEventListener("click", () => openEditModal(null));

document.getElementById("slot-form").addEventListener("submit", async e => {
    e.preventDefault();
    const payload = {
        schedule_id: document.getElementById("form-schedule-id").value,
        group_id: activeGroupId,
        day_of_week: document.getElementById("form-day").value,
        pair_number: document.getElementById("form-pair").value,
        request_id: document.getElementById("form-request").value,
        room_id: document.getElementById("form-room").value
    };
    const res = await fetch("api.php?action=save_slot", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload)
    });
    const ans = await res.json();
    if (ans.status === "ok") {
        activeDay = Number(payload.day_of_week);
        document.querySelectorAll(".day-btn").forEach(b => b.classList.toggle("active", Number(b.dataset.day) === activeDay));
        closeModal();
        await loadState();
    } else {
        document.getElementById("form-error").textContent = "❌ " + ans.message;
    }
});

document.getElementById("btn-generate").addEventListener("click", async () => {
    const res = await fetch("api.php?action=generate");
    const ans = await res.json();
    if (ans.status === "ok") {
        alert("✅ Расписание составлено! Размещено пар: " + ans.placed);
        await loadState();
    } else alert("❌ " + ans.message);
});

document.getElementById("btn-approve").addEventListener("click", async () => {
    if (!confirm("Подтвердить и утвердить текущее расписание для всех 5 групп?")) return;
    const res = await fetch("api.php?action=approve", { method: "POST" });
    const ans = await res.json();
    if (ans.status === "ok") {
        alert("🎉 Расписание утверждено (" + ans.approved_at + ")!");
        await loadState();
    } else alert("❌ " + ans.message);
});

document.getElementById("group-select").addEventListener("change", e => {
    activeGroupId = Number(e.target.value);
    renderScheduleDay();
});

document.querySelectorAll(".day-btn").forEach(btn => {
    btn.addEventListener("click", () => {
        document.querySelectorAll(".day-btn").forEach(b => b.classList.remove("active"));
        btn.classList.add("active");
        activeDay = Number(btn.dataset.day);
        renderScheduleDay();
    });
});

document.getElementById("btn-demo").addEventListener("click", async () => {
    const btn = document.getElementById("btn-demo");
    btn.disabled = true;
    btn.textContent = "⏳ Загрузка...";
    try {
        const res = await fetch("api.php?action=seed_demo", { method: "POST" });
        const ans = await res.json();
        if (ans.status === "ok") {
            await loadState();
            alert("✅ " + ans.message);
        } else {
            alert("❌ " + ans.message);
        }
    } catch (e) {
        alert("Ошибка запроса к api.php: " + e.message);
    } finally {
        btn.disabled = false;
        btn.textContent = "📥 Заполнить демо (1000 ч.)";
    }
});


document.getElementById("btn-export").addEventListener("click", () => {
    if (!appState || appState.schedule.length === 0) return alert("Сначала сформируйте расписание!");
    let html = `<meta charset="UTF-8"><table border="1"><tr><th>Группа</th><th>День</th><th>Пара</th><th>Время</th><th>Дисциплина</th><th>Тип</th><th>Преподаватель</th><th>Аудитория</th></tr>`;
    appState.schedule.forEach(s => {
        html += `<tr><td>${s.group_name}</td><td>${DAY_NAMES[s.day_of_week]}</td><td>${s.pair_number}</td><td>${PAIR_TIMES[s.pair_number]}</td><td>${s.discipline_name}</td><td>${TYPE_NAMES[s.class_type]}</td><td>${s.teacher_name}</td><td>${s.room_name}</td></tr>`;
    });
    html += `</table>`;
    const a = document.createElement("a");
    a.href = URL.createObjectURL(new Blob([html], { type: "application/vnd.ms-excel" }));
    a.download = "Утвержденное_расписание.xls";
    a.click();
});

document.getElementById("btn-reset").addEventListener("click", async () => {
    if (!confirm("Очистить все заявки и расписание?")) return;
    await fetch("api.php?action=reset", { method: "POST" });
    await loadState();
});

loadState();
