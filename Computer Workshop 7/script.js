const showBtn = document.getElementById('showFormBtn');
const formContainer = document.querySelector('.ticket-form-container');
const ticketForm = document.getElementById('addTicketForm');
const closeFormBtn = document.getElementById('closeFormBtn');
const resultsContainer = document.getElementById('results');
const searchInput = document.getElementById('status-search');
const successMsg = document.getElementById('success-msg');
const errorMsg = document.getElementById('js-error-msg');
const subjectInput = document.getElementById('subject');
const descInput = document.getElementById('description');
const priorityInput = document.getElementById('priority');
const slaInput = document.getElementById('sla_hours');
const paginationControls = document.getElementById('pagination-controls');
const shownCounter = document.getElementById('shown-counter');
const loadMoreBtn = document.getElementById('loadMoreBtn');

const PAGE_SIZE = 100;
let allLoadedTickets = [];
let renderedCount = 0;
let activeController = null;
let searchDebounceTimer = null;

function escapeHtml(unsafe) {
    return (unsafe ?? '').toString()
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function formatStatus(status) {
    switch (status) {
        case 'open': return '<span style="color: green; font-weight: bold;">Відкритий</span>';
        case 'closed': return '<span style="color: gray;">Закритий</span>';
        case 'in_progress': return '<span style="color: orange; font-weight: bold;">В роботі</span>';
        default: return '<span>Невідомо</span>';
    }
}

function getPriorityBadge(priority) {
    if (priority === 'high') return '<span class="badge urgent">Терміновий</span>';
    if (priority === 'medium') return '<span class="badge medium">Середній</span>';
    return '<span class="badge low">Низький</span>';
}

function updateStats(open, inProgress, closed) {
    const o = document.getElementById('stat-open');
    const p = document.getElementById('stat-progress');
    const c = document.getElementById('stat-closed');
    if (o) o.textContent = open;
    if (p) p.textContent = inProgress;
    if (c) c.textContent = closed;
}

function renderTicketCard(ticket) {
    const slaWarningHtml = ticket.is_overdue
        ? '<div class="sla-warning"><b>Увага:</b> SLA прострочено!</div>'
        : '';
    const safeId = Number(ticket.id) || 0;
    const safeSubject = escapeHtml(ticket.subject);
    const safeDescription = escapeHtml(ticket.description).replace(/\n/g, '<br>');
    const safeCreatedAt = escapeHtml(ticket.created_at || 'Невідомо');
    const slaText = ticket.sla_hours !== null && ticket.sla_hours !== undefined
        ? ` | SLA: ${escapeHtml(ticket.sla_hours)} год.`
        : '';

    return `
        <div class="ticket-card">
            <div class="ticket-actions">
                <button type="button" class="btn-edit" onclick="editTicket(${safeId})">✎ Ред.</button>
                <button type="button" class="btn-delete" onclick="deleteTicket(${safeId})">✖ Видалити</button>
            </div>
            <div class="ticket-status">${formatStatus(ticket.status)}</div>
            ${getPriorityBadge(ticket.priority)}

            <div class="ticket-info" style="margin-top: 15px; margin-bottom: 15px; line-height: 1.6;">
                Тема: ${safeSubject}<br>
                Опис: ${safeDescription}<br>
                Дата створення: ${safeCreatedAt}${slaText}
            </div>

            ${slaWarningHtml}
            <form class="status-update-form">
                <select class="status-select" onchange="updateTicketStatus(${safeId}, this.value)">
                    <option value="open" ${ticket.status === 'open' ? 'selected' : ''}>Відкритий</option>
                    <option value="in_progress" ${ticket.status === 'in_progress' ? 'selected' : ''}>В роботі</option>
                    <option value="closed" ${ticket.status === 'closed' ? 'selected' : ''}>Закритий</option>
                </select>
            </form>
        </div>
    `;
}

function renderNextBatch(reset = false) {
    if (reset) {
        resultsContainer.innerHTML = '';
        renderedCount = 0;
    }

    const slice = allLoadedTickets.slice(renderedCount, renderedCount + PAGE_SIZE);
    if (slice.length > 0) {
        resultsContainer.insertAdjacentHTML('beforeend', slice.map(renderTicketCard).join(''));
        renderedCount += slice.length;
    }

    if (paginationControls && shownCounter) {
        if (allLoadedTickets.length > renderedCount) {
            shownCounter.textContent = `Показано ${renderedCount} із ${allLoadedTickets.length} тікетів`;
            paginationControls.style.display = 'block';
        } else {
            paginationControls.style.display = 'none';
        }
    }
}

if (loadMoreBtn) {
    loadMoreBtn.addEventListener('click', () => renderNextBatch(false));
}

if (showBtn && formContainer) {
    showBtn.addEventListener('click', () => {
        if (errorMsg) errorMsg.style.display = 'none';
        formContainer.style.display = 'block';
        showBtn.style.display = 'none';
    });
}

if (closeFormBtn && formContainer && showBtn) {
    closeFormBtn.addEventListener('click', () => {
        ticketForm.reset();
        document.getElementById('ticket_id').value = '';
        const submitBtn = document.querySelector('#addTicketForm button[type="submit"]');
        if (submitBtn) submitBtn.textContent = 'Створити тікет';
        if (errorMsg) errorMsg.style.display = 'none';
        formContainer.style.display = 'none';
        showBtn.style.display = 'flex';
    });
}

if (descInput) {
    descInput.addEventListener('input', () => {
        if (!document.getElementById('ticket_id').value) {
            localStorage.setItem('ticketDraft', descInput.value);
        }
    });

    document.addEventListener('DOMContentLoaded', () => {
        const savedDraft = localStorage.getItem('ticketDraft');
        if (savedDraft && !document.getElementById('ticket_id').value) {
            descInput.value = savedDraft;
        }
    });
}

function parseJsonSafe(response) {
    return response.text().then((text) => {
        try {
            return JSON.parse(text);
        } catch {
            throw new Error(`Некоректна відповідь сервера (HTTP ${response.status})`);
        }
    });
}

function loadTickets(query = '') {
    if (activeController) {
        activeController.abort();
    }
    activeController = new AbortController();

    const trimmed = query.trim();
    const url = trimmed
        ? `api.php?resource=tickets&status=${encodeURIComponent(trimmed)}`
        : 'api.php?resource=tickets';

    fetch(url, { signal: activeController.signal })
        .then((response) => parseJsonSafe(response).then((data) => ({ ok: response.ok, data })))
        .then(({ ok, data }) => {
            if (!ok || !Array.isArray(data)) {
                const msg = (data && data.error) ? data.error : 'Помилка завантаження даних';
                resultsContainer.innerHTML = `<p class="error-msg">${escapeHtml(msg)}</p>`;
                if (paginationControls) paginationControls.style.display = 'none';
                return;
            }

            if (data.length === 0) {
                allLoadedTickets = [];
                resultsContainer.innerHTML = '<p>Тікетів наразі немає</p>';
                if (paginationControls) paginationControls.style.display = 'none';
                updateStats(0, 0, 0);
                return;
            }

            let open = 0;
            let inProgress = 0;
            let closed = 0;

            for (const ticket of data) {
                if (ticket.status === 'open') open++;
                else if (ticket.status === 'in_progress') inProgress++;
                else if (ticket.status === 'closed') closed++;
            }

            allLoadedTickets = data;
            updateStats(open, inProgress, closed);
            renderNextBatch(true);
        })
        .catch((error) => {
            if (error.name === 'AbortError') return;
            resultsContainer.innerHTML = `<p class="error-msg">Помилка завантаження: ${escapeHtml(error.message)}</p>`;
            if (paginationControls) paginationControls.style.display = 'none';
        });
}

if (searchInput) {
    searchInput.addEventListener('input', (event) => {
        clearTimeout(searchDebounceTimer);
        const value = event.target.value;
        searchDebounceTimer = setTimeout(() => loadTickets(value), 250);
    });
}

window.updateTicketStatus = function (ticketId, newStatus) {
    const formData = new FormData();
    formData.append('ticket_id', ticketId);
    formData.append('status', newStatus);
    formData.append('action', 'update_status');

    fetch('api.php?resource=tickets', {
        method: 'POST',
        body: formData,
    })
        .then(parseJsonSafe)
        .then((data) => {
            if (data.success) {
                loadTickets(searchInput ? searchInput.value : '');
            } else {
                alert('Помилка оновлення статусу: ' + (data.error || ''));
            }
        })
        .catch((err) => alert('Помилка з\'єднання: ' + err.message));
};

window.deleteTicket = function (ticketId) {
    if (!confirm('Видалити цей тікет?')) return;

    const formData = new FormData();
    formData.append('ticket_id', ticketId);
    formData.append('action', 'delete');

    fetch('api.php?resource=tickets', {
        method: 'POST',
        body: formData,
    })
        .then(parseJsonSafe)
        .then((data) => {
            if (data.success) {
                loadTickets(searchInput ? searchInput.value : '');
            } else {
                alert('Помилка видалення: ' + (data.error || ''));
            }
        })
        .catch((err) => alert('Помилка з\'єднання: ' + err.message));
};

window.editTicket = function (ticketId) {
    fetch(`api.php?resource=tickets&id=${encodeURIComponent(ticketId)}`)
        .then(parseJsonSafe)
        .then((ticket) => {
            if (ticket.error) {
                alert(ticket.error);
                return;
            }

            document.getElementById('ticket_id').value = ticket.id;
            subjectInput.value = ticket.subject;
            descInput.value = ticket.description;
            priorityInput.value = ticket.priority;

            if (slaInput) {
                slaInput.value = ticket.sla_hours || 24;
            }

            const submitBtn = document.querySelector('#addTicketForm button[type="submit"]');
            if (submitBtn) {
                submitBtn.textContent = 'Оновити тікет';
            }

            if (errorMsg) errorMsg.style.display = 'none';
            formContainer.style.display = 'block';
            showBtn.style.display = 'none';
        })
        .catch((err) => alert('Помилка завантаження тікета: ' + err.message));
};

if (ticketForm) {
    ticketForm.addEventListener('submit', (event) => {
        event.preventDefault();

        if (successMsg) successMsg.style.display = 'none';
        if (errorMsg) errorMsg.style.display = 'none';

        const subjectVal = subjectInput ? subjectInput.value.trim() : '';
        const descVal = descInput ? descInput.value.trim() : '';
        const priorityVal = priorityInput ? priorityInput.value : '';
        const slaVal = slaInput ? Number(slaInput.value) : 24;

        const clientErrors = [];
        if (subjectVal.length < 3 || subjectVal.length > 255) {
            clientErrors.push('Назва має бути від 3 до 255 символів.');
        }
        if (descVal.length < 15 || descVal.length > 500) {
            clientErrors.push('Опис має бути від 15 до 500 символів.');
        }
        if (priorityVal === 'high' && (!Number.isInteger(slaVal) || slaVal < 1 || slaVal > 72)) {
            clientErrors.push('SLA має бути цілим числом від 1 до 72 годин.');
        }

        if (clientErrors.length > 0) {
            if (errorMsg) {
                errorMsg.innerHTML = clientErrors.map(escapeHtml).join('<br>');
                errorMsg.style.display = 'block';
            }
            return;
        }

        const ticketIdVal = document.getElementById('ticket_id').value;
        const formData = new FormData(ticketForm);
        if (ticketIdVal) {
            formData.append('action', 'update');
        }

        fetch('api.php?resource=tickets', {
            method: 'POST',
            body: formData,
        })
            .then(parseJsonSafe)
            .then((data) => {
                if (data.success) {
                    ticketForm.reset();
                    document.getElementById('ticket_id').value = '';
                    const submitBtn = document.querySelector('#addTicketForm button[type="submit"]');
                    if (submitBtn) submitBtn.textContent = 'Створити тікет';
                    localStorage.removeItem('ticketDraft');

                    formContainer.style.display = 'none';
                    showBtn.style.display = 'flex';
                    loadTickets(searchInput ? searchInput.value : '');
                } else if (errorMsg) {
                    const messages = Array.isArray(data.errors)
                        ? data.errors.map(escapeHtml).join('<br>')
                        : escapeHtml(data.error || 'Помилка збереження');
                    errorMsg.innerHTML = messages;
                    errorMsg.style.display = 'block';
                }
            })
            .catch(() => {
                if (errorMsg) {
                    errorMsg.textContent = "Помилка з'єднання з сервером";
                    errorMsg.style.display = 'block';
                }
            });
    });
}

document.addEventListener('DOMContentLoaded', () => {
    loadTickets();
});