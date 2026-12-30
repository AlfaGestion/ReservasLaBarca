(function () {
    document.querySelectorAll('a[href="#mis-reservas"]').forEach(link => {
        link.href = `${window.location.pathname}?vista=mis-reservas#mis-reservas`
    })
    const config = window.playerBookingConfig || {}
    const adminMode = new URLSearchParams(window.location.search).get('admin') === '1'
    if (adminMode) {
        document.body.classList.add('admin-reservation-mode')
        config.adminMode = true
        config.quoteUrl = `${config.quoteUrl}?admin=1`
        config.availabilityUrl = `${config.availabilityUrl}?admin=1`
    }
    const form = document.getElementById('player-booking-form')
    if (!form) return

    const screens = [...document.querySelectorAll('.wizard-screen[data-step]')]
    const contextByStep = {}
    screens.filter(screen => Number(screen.dataset.step) >= 2 && Number(screen.dataset.step) <= 5).forEach(screen => {
        const context = document.createElement('div')
        context.className = 'wizard-context'
        context.hidden = true
        screen.querySelector('.wizard-screen-heading')?.appendChild(context)
        contextByStep[Number(screen.dataset.step)] = context
    })
    const progress = [...document.querySelectorAll('[data-progress-step]')]
    const serviceButtons = [...document.querySelectorAll('.service-choice')]
    const date = document.getElementById('booking-date')
    const fieldPicker = document.getElementById('field-picker')
    const fieldEmpty = document.getElementById('field-empty')
    const slots = document.getElementById('booking-slots')
    const from = document.getElementById('booking-from')
    const until = document.getElementById('booking-until')
    const loading = document.getElementById('booking-loading')
    const timeMessage = document.getElementById('booking-time-message')
    const changeDateButton = document.createElement('button')
    changeDateButton.type = 'button'
    changeDateButton.className = 'button button-ghost'
    changeDateButton.textContent = 'Elegir otra fecha'
    changeDateButton.hidden = true
    timeMessage?.after(changeDateButton)
    if (timeMessage) {
        new MutationObserver(() => {
            changeDateButton.hidden = !timeMessage.textContent.includes('No hay horarios disponibles')
        }).observe(timeMessage, { childList: true, characterData: true, subtree: true })
    }
    const formMessage = document.getElementById('booking-form-message')
    const dateMessage = document.getElementById('booking-date-message')
    const fieldNext = document.querySelector('[data-step="3"] .wizard-next')
    const timeNext = document.querySelector('[data-step="4"] .wizard-next')
    const quoteButton = document.getElementById('booking-quote')
    const summaryScreen = document.getElementById('booking-summary-screen')
    const resultScreen = document.getElementById('booking-result-screen')
    const formScreen = document.querySelector('.booking-wizard-form')
    const aside = document.getElementById('reservation-aside')
    const myBookings = document.getElementById('mis-reservas')
    const summary = document.getElementById('booking-summary')
    const summaryError = document.getElementById('booking-summary-error')
    const confirmButton = document.getElementById('booking-confirm')
    const payment = document.getElementById('booking-payment')
    const resultEditButton = document.getElementById('booking-result-edit')
    let adminEmailInput = null
    if (adminMode) {
        document.querySelector('.reservation-head')?.remove()
        document.querySelector('.player-header')?.remove()
        document.querySelector('.mobile-nav')?.remove()
        document.getElementById('mis-reservas')?.remove()
        document.querySelector('.reservation-head > a[href="#mis-reservas"]')?.remove()
        document.getElementById('reservation-aside')?.remove()
        ;['booking-name', 'booking-phone', 'booking-locality'].forEach(id => { const input = document.getElementById(id); if (input) input.value = '' })
        const fields = document.querySelector('.wizard-player-fields')
        if (fields) {
            const wrapper = document.createElement('div')
            wrapper.className = 'admin-customer-email'
            const emailLabel = document.createElement('label')
            emailLabel.htmlFor = 'booking-email'
            emailLabel.textContent = 'Email del cliente'
            wrapper.appendChild(emailLabel)
            adminEmailInput = document.createElement('input')
            adminEmailInput.id = 'booking-email'; adminEmailInput.type = 'email'; adminEmailInput.autocomplete = 'email'
            const customerButton = document.createElement('button')
            customerButton.type = 'button'; customerButton.className = 'button button-ghost button-small admin-customer-search-button'; customerButton.innerHTML = '<i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>'; customerButton.setAttribute('aria-label', 'Buscar cliente')
            const clearCustomerButton = document.createElement('button')
            clearCustomerButton.type = 'button'; clearCustomerButton.className = 'button button-ghost button-small admin-customer-clear-button'; clearCustomerButton.innerHTML = '<i class="fa-solid fa-eraser" aria-hidden="true"></i>'; clearCustomerButton.setAttribute('aria-label', 'Limpiar datos del cliente'); clearCustomerButton.title = 'Limpiar datos del cliente'
            const customerPicker = document.createElement('div')
            customerPicker.className = 'admin-customer-picker'; customerPicker.hidden = true
            customerPicker.innerHTML = '<div class="admin-customer-dialog" role="dialog" aria-modal="true" aria-labelledby="admin-customer-title"><div class="admin-customer-dialog-head"><div><span class="eyebrow orange">CLIENTES</span><h3 id="admin-customer-title">Seleccionar cliente</h3><p>Buscá por nombre, teléfono o email y hacé doble clic para seleccionar.</p></div><button type="button" class="admin-customer-close" aria-label="Cerrar">×</button></div><input type="search" placeholder="Buscar por nombre, teléfono o email" aria-label="Buscar cliente"><div class="admin-customer-results"></div></div>'
            wrapper.appendChild(adminEmailInput); wrapper.appendChild(customerButton); wrapper.appendChild(clearCustomerButton); wrapper.appendChild(customerPicker); fields.prepend(wrapper)
            const customerSearch = customerPicker.querySelector('input')
            const customerResults = customerPicker.querySelector('.admin-customer-results')
            const closeCustomerPicker = () => { customerPicker.hidden = true; customerButton.focus() }
            clearCustomerButton.addEventListener('click', () => {
                adminEmailInput.value = ''
                ;['booking-name', 'booking-phone', 'booking-locality'].forEach(id => { const input = document.getElementById(id); if (input) input.value = '' })
                customerResults.innerHTML = ''
                document.getElementById('booking-find-players')?.dispatchEvent(new Event('change'))
                adminEmailInput.focus()
            })
            customerPicker.querySelector('.admin-customer-close')?.addEventListener('click', closeCustomerPicker)
            customerPicker.addEventListener('click', event => { if (event.target === customerPicker) closeCustomerPicker() })
            customerButton.addEventListener('click', () => { customerPicker.hidden = false; customerSearch.focus(); loadCustomers('') })
            let customerSearchTimer
            const loadCustomers = async (term) => {
                customerResults.textContent = 'Buscando clientes…'
                try {
                    const url = new URL('../../admin/portal/jugadores/listado', config.createUrl); url.searchParams.set('search', term)
                    const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }); const result = await response.json(); customerResults.innerHTML = ''
                    ;(result.data || []).forEach(customer => { const option = document.createElement('button'); option.type = 'button'; option.className = 'admin-customer-option'; option.innerHTML = `<strong>${escapeHtml(`${customer.first_name || customer.name || ''} ${customer.last_name || ''}`.trim())}</strong><span>${escapeHtml(customer.email || 'Sin email')} · ${escapeHtml(customer.phone || 'Sin teléfono')}</span>`; option.addEventListener('click', () => { customerResults.querySelectorAll('.admin-customer-option').forEach(item => item.classList.remove('is-selected')); option.classList.add('is-selected') }); option.addEventListener('dblclick', () => { document.getElementById('booking-name').value = `${customer.first_name || customer.name || ''} ${customer.last_name || ''}`.trim(); document.getElementById('booking-phone').value = customer.phone || ''; document.getElementById('booking-locality').value = customer.locality || customer.city || ''; adminEmailInput.value = customer.email || ''; document.getElementById('booking-find-players')?.dispatchEvent(new Event('change')); closeCustomerPicker() }); customerResults.appendChild(option) })
                    if (!result.data?.length) customerResults.textContent = 'No encontramos clientes.'
                } catch (error) { customerResults.textContent = 'No pudimos cargar los clientes.' }
            }
            customerSearch.addEventListener('input', () => { clearTimeout(customerSearchTimer); customerSearchTimer = setTimeout(() => loadCustomers(customerSearch.value.trim()), 250) })
        }
    }
    const cancelUrl = config.cancelUrl || (config.createUrl ? new URL('../../cancelPendingMpReservation', config.createUrl).toString() : '')
    if (resultEditButton) resultEditButton.textContent = 'Cancelar reserva y volver'
    const paymentPrepScreen = document.createElement('section')
    paymentPrepScreen.className = 'booking-screen booking-payment-prep-screen'
    paymentPrepScreen.hidden = true
    paymentPrepScreen.innerHTML = '<div class="booking-screen-heading"><span class="eyebrow orange">PAGO DE RESERVA</span><h2>Revisá y pagá tu reserva</h2><p>La reserva se crea recién cuando presionás «Pagar con Mercado Pago».</p></div><div class="booking-summary-card"><div id="booking-payment-summary"></div><label class="booking-terms-check"><input type="checkbox" id="booking-terms"><span>Acepto las normas y condiciones de uso del complejo.</span></label><div id="booking-payment-error" class="booking-alert booking-alert-error" hidden></div><div class="booking-summary-actions"><button type="button" class="button button-ghost" id="booking-payment-back">Volver y editar</button><button type="button" class="button button-primary" id="booking-pay">Pagar con Mercado Pago</button></div></div>'
    resultScreen.before(paymentPrepScreen)
    const paymentSummary = paymentPrepScreen.querySelector('#booking-payment-summary')
    const paymentError = paymentPrepScreen.querySelector('#booking-payment-error')
    const paymentTerms = paymentPrepScreen.querySelector('#booking-terms')
    const paymentBack = paymentPrepScreen.querySelector('#booking-payment-back')
    const payButton = paymentPrepScreen.querySelector('#booking-pay')
    let csrf = document.querySelector('meta[name="csrf-token"]')?.content || ''
    const addonSection = document.getElementById('addon-section')
    const addonBox = document.getElementById('addon-fields')
    const addQuincho = document.getElementById('booking-add-quincho')
    const addonField = document.getElementById('booking-addon-field')
    const addonFrom = document.getElementById('booking-addon-from')
    const addonUntil = document.getElementById('booking-addon-until')
    let step = 1
    let selectedService = ''
    let selectedField = ''
    let quote = null
    let pendingPayment = null
    let requestId = 0
    let calendarMonth = new Date(`${date.value}T12:00:00`)

    const money = value => '$ ' + Number(value || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
    const message = (element, text, error = false) => { if (!element) return; element.textContent = text || ''; element.hidden = !text; element.classList.toggle('booking-alert-error', error) }
    const serviceFields = () => config.fieldsByService?.[selectedService] || []
    const resetSelect = (select, label) => { if (!select) return; select.innerHTML = ''; select.add(new Option(label, '')); select.disabled = true }

    const dateTrigger = document.getElementById('booking-date-trigger')
    const calendar = document.getElementById('booking-calendar')
    const calendarTitle = calendar?.querySelector('[data-calendar-title]')
    const calendarDays = calendar?.querySelector('[data-calendar-days]')
    const formatDate = value => value ? value.split('-').reverse().join('/') : 'Seleccioná una fecha'
    const renderCalendar = () => {
        if (!calendarDays || !calendarTitle) return
        const year = calendarMonth.getFullYear()
        const month = calendarMonth.getMonth()
        calendarTitle.textContent = new Intl.DateTimeFormat('es-AR', { month: 'long', year: 'numeric' }).format(calendarMonth)
        calendarDays.innerHTML = ''
        const firstDay = (new Date(year, month, 1).getDay() + 6) % 7
        const daysInMonth = new Date(year, month + 1, 0).getDate()
        const today = date.min
        for (let index = 0; index < firstDay; index++) calendarDays.appendChild(document.createElement('span'))
        for (let day = 1; day <= daysInMonth; day++) {
            const value = `${year}-${String(month + 1).padStart(2, '0')}-${String(day).padStart(2, '0')}`
            const button = document.createElement('button')
            button.type = 'button'; button.textContent = day; button.dataset.date = value
            button.disabled = value < today
            if (value === date.value) button.classList.add('is-selected')
            button.addEventListener('click', () => { date.value = value; dateTrigger.querySelector('span').textContent = formatDate(value); calendar.hidden = true; dateTrigger.setAttribute('aria-expanded', 'false'); date.dispatchEvent(new Event('change', { bubbles: true })) })
            button.addEventListener('dblclick', () => { if (!button.disabled) { date.value = value; dateTrigger.querySelector('span').textContent = formatDate(value); calendar.hidden = true; dateTrigger.setAttribute('aria-expanded', 'false'); date.dispatchEvent(new Event('change', { bubbles: true })); showStep(3) } })
            calendarDays.appendChild(button)
        }
    }
    if (dateTrigger && calendar) {
        dateTrigger.querySelector('span').textContent = formatDate(date.value)
        dateTrigger.addEventListener('click', () => { calendar.hidden = !calendar.hidden; dateTrigger.setAttribute('aria-expanded', String(!calendar.hidden)); if (!calendar.hidden) renderCalendar() })
        dateTrigger.addEventListener('dblclick', () => { if (date.value) showStep(3) })
        calendar.querySelector('[data-calendar-prev]')?.addEventListener('click', () => { calendarMonth.setMonth(calendarMonth.getMonth() - 1); renderCalendar() })
        calendar.querySelector('[data-calendar-next]')?.addEventListener('click', () => { calendarMonth.setMonth(calendarMonth.getMonth() + 1); renderCalendar() })
    }
    const cookieValue = name => {
        const prefix = `${name}=`
        const item = document.cookie.split('; ').find(value => value.startsWith(prefix))
        return item ? decodeURIComponent(item.slice(prefix.length)) : ''
    }

    const syncCsrfToken = () => {
        // CodeIgniter regenera la cookie después de cada POST protegido.
        const cookieToken = cookieValue('csrf_cookie_name')
        if (cookieToken) csrf = cookieToken
        const meta = document.querySelector('meta[name="csrf-token"]')
        if (meta?.content && !cookieToken) csrf = meta.content
    }

    const postJson = async (url, body) => {
        syncCsrfToken()
        const response = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(body) })
        const refreshedToken = cookieValue('csrf_cookie_name')
        if (refreshedToken) {
            csrf = refreshedToken
            document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', refreshedToken)
        }
        let data = {}
        try { data = await response.json() } catch (error) { data = {} }
        if (data?.data?.csrfToken) {
            csrf = data.data.csrfToken
            document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', csrf)
        }
        if (!response.ok || data.error) {
            const fallback = response.status === 403
                ? 'Tu sesión de seguridad venció. Actualizá la página e intentá nuevamente.'
                : 'No pudimos completar la operación. Intentá nuevamente.'
            throw new Error(data.message || fallback)
        }
        return data
    }

    function updateProgress() {
        progress.forEach(item => { const number = Number(item.dataset.progressStep); item.classList.toggle('is-active', number === step); item.classList.toggle('is-complete', number < step) })
    }

    function selectedServiceName() {
        return config.fieldsByService && selectedService
            ? (serviceButtons.find(button => button.dataset.service === selectedService)?.querySelector('strong')?.textContent || selectedService)
            : ''
    }

    function selectedFieldName() {
        const field = serviceFields().find(item => String(item.id) === String(selectedField))
        return field?.name || ''
    }

    function updateStepContext() {
        const serviceName = selectedServiceName()
        const dateName = date.value ? date.value.split('-').reverse().join('/') : ''
        const fieldName = selectedFieldName()
        const schedule = from.value && until.value ? `${from.value} a ${until.value}` : ''
        const values = {
            2: serviceName,
            3: [serviceName, dateName].filter(Boolean).join(' · '),
            4: [serviceName, dateName, fieldName].filter(Boolean).join(' · '),
            5: [serviceName, dateName, fieldName, schedule].filter(Boolean).join(' · '),
        }
        Object.entries(contextByStep).forEach(([number, element]) => {
            element.textContent = values[number] || ''
            element.hidden = !values[number]
        })
    }

    function enforceActiveScreen() {
        screens.forEach(screen => { screen.hidden = Number(screen.dataset.step) !== step })
        updateProgress()
    }

    function showStep(nextStep) {
        step = Math.max(1, Math.min(5, nextStep))
        screens.forEach(screen => { screen.hidden = Number(screen.dataset.step) !== step })
        updateStepContext()
        updateProgress()
        if (step === 3) renderFields()
        if (step === 4) loadPrimarySlots()
        if (step === 5) {
            updateAddonVisibility()
            const serviceSettings = config.matchSettingsByService?.[selectedService] || config.matchSettings || {}
            renderMatchSearchOption({
                match_search_enabled: config.adminMode || (Array.isArray(config.sportServiceCodes) && config.sportServiceCodes.includes(selectedService) && Number(serviceSettings.portal_enabled ?? 1) === 1),
                match_settings: config.adminMode ? { ...serviceSettings, search_players: 1, search_players_in_reservation: 1 } : serviceSettings,
            })
        }
        const heading = screens.find(screen => Number(screen.dataset.step) === step)?.querySelector('h2')
        if (heading) { heading.tabIndex = -1; heading.focus({ preventScroll: true }) }
    }

    function renderFields() {
        const fields = serviceFields()
        fieldPicker.innerHTML = ''
        selectedField = fields.some(item => String(item.id) === String(selectedField)) ? selectedField : ''
        fields.forEach(item => {
            const button = document.createElement('button')
            button.type = 'button'; button.className = 'wizard-choice field-choice'; button.dataset.field = item.id; button.setAttribute('role', 'radio'); button.setAttribute('aria-checked', String(String(item.id) === String(selectedField)))
            button.innerHTML = `<span class="field-choice-icon"><i class="fa-solid fa-location-dot" aria-hidden="true"></i></span><strong>${escapeHtml(item.name || 'Espacio')}</strong><small>${item.description ? escapeHtml(item.description) : 'Instalación disponible'}</small>`
            if (String(item.id) === String(selectedField)) button.classList.add('selected')
            button.addEventListener('click', () => { selectedField = String(item.id); selectedSlot('', ''); renderFields(); fieldNext.disabled = false })
            button.addEventListener('dblclick', () => { if (selectedField === String(item.id)) showStep(4) })
            fieldPicker.appendChild(button)
        })
        fieldEmpty.hidden = fields.length > 0
        fieldNext.disabled = !selectedField
    }

    function selectedSlot(slotFrom, slotUntil) {
        from.value = slotFrom; until.value = slotUntil; timeNext.disabled = !(slotFrom && slotUntil)
        slots?.querySelectorAll('.slot-choice').forEach(button => { const active = button.dataset.from === slotFrom && button.dataset.until === slotUntil; button.classList.toggle('selected', active); button.setAttribute('aria-checked', String(active)) })
        updateStepContext()
    }

    async function loadSlots(fieldId, target, isAddon = false) {
        if (!fieldId || !date.value) return []
        const separator = config.availabilityUrl.includes('?') ? '&' : '?'
        const response = await fetch(`${config.availabilityUrl}${separator}field_id=${encodeURIComponent(fieldId)}&date=${encodeURIComponent(date.value)}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        })
        const contentType = response.headers.get('content-type') || ''
        let result = {}
        if (contentType.includes('application/json')) {
            try { result = await response.json() } catch (error) { result = {} }
        }
        if (!contentType.includes('application/json')) {
            throw new Error(response.status === 401 || response.redirected
                ? 'Tu sesion vencio. Actualiza la pagina e inicia sesion nuevamente.'
                : 'No pudimos cargar los horarios disponibles. Intenta nuevamente.')
        }
        if (!response.ok || result.error) throw new Error(result.message || 'No pudimos cargar los horarios disponibles. Intentá nuevamente.')
        return result.data.slots || []
    }

    async function loadPrimarySlots() {
        if (!selectedField) return
        const currentRequest = ++requestId
        loading.hidden = false; slots.innerHTML = ''; message(timeMessage, ''); changeDateButton.hidden = true; selectedSlot('', '')
        try {
            const available = await loadSlots(selectedField, slots)
            if (currentRequest !== requestId) return
            available.forEach(slot => {
                const button = document.createElement('button'); button.type = 'button'; button.className = 'slot-choice'; button.dataset.from = slot.from; button.dataset.until = slot.until; button.setAttribute('role', 'radio'); button.setAttribute('aria-checked', 'false'); button.disabled = !slot.available
                button.innerHTML = `<strong>${escapeHtml(slot.from)}</strong><small>${escapeHtml(slot.until)}${slot.available ? '' : ' · No disponible'}</small>`
                if (slot.available) {
                    button.addEventListener('click', () => selectedSlot(slot.from, slot.until))
                    button.addEventListener('dblclick', () => { selectedSlot(slot.from, slot.until); showStep(5) })
                }
                slots.appendChild(button)
            })
            if (!available.some(slot => slot.available)) message(timeMessage, 'No hay horarios disponibles para esta fecha. Elegí otra fecha.', false)
        } catch (error) { message(timeMessage, error.message || 'No pudimos cargar los horarios disponibles. Intentá nuevamente.', true) }
        loading.hidden = true
    }

    async function loadAddonSlots() {
        if (!addonField?.value) return
        try {
            const available = await loadSlots(addonField.value, addonFrom, true)
            resetSelect(addonFrom, 'Desde'); resetSelect(addonUntil, 'Hasta')
            available.filter(slot => slot.available).forEach(slot => addonFrom.add(new Option(slot.from, slot.from)))
            addonFrom.disabled = available.filter(slot => slot.available).length === 0
            addonFrom._slots = available
        } catch (error) { message(document.getElementById('addon-message'), error.message || 'No pudimos cargar los horarios del adicional.', true) }
    }

    function updateAddonVisibility() {
        const field = serviceFields().find(item => String(item.id) === String(selectedField))
        const allowed = Boolean(field && Number(field.allows_quincho_addon || 0) === 1 && (config.fieldsByService?.quincho || []).length)
        if (addonSection) addonSection.hidden = !allowed
        if (!allowed && addQuincho) { addQuincho.checked = false; addonBox.hidden = true }
    }

    function renderMatchSearchOption(data) {
        const existing = document.getElementById('booking-match-search'); existing?.remove()
        if (!data?.match_search_enabled || !(Number(data?.match_settings?.search_players ?? data?.match_settings?.search_players_in_reservation ?? 0) === 1)) return
        const settings = data.match_settings
        const box = document.createElement('div'); box.id = 'booking-match-search'; box.className = 'wizard-addon';
        const paymentOptions = `${Number(settings.payment_mode_organizer_deposit) ? '<option value="organizer_deposit">El organizador paga la seña</option>' : ''}${Number(settings.payment_mode_split) && Number(settings.allow_paid_join) ? '<option value="split">Cada jugador paga su parte</option>' : ''}${Number(settings.payment_mode_venue) ? '<option value="venue">Todos pagan en la cancha</option>' : ''}`
        const maxStarters = Math.max(Number(settings.min_players || 2), Number(settings.max_starters || settings.max_players || 30))
        const substitutesAllowed = Number(settings.allow_substitutes || 0) === 1
        const maxSubstitutes = substitutesAllowed ? Math.max(0, Number(settings.max_substitutes || 0)) : 0
        const defaultSubstitutes = substitutesAllowed ? Math.min(maxSubstitutes, Math.max(0, Number(settings.default_substitutes || 0))) : 0
        const padelCategories = '<option value="">Sin especificar</option><option value="principiante">Principiante</option><option value="8">8.ª categoría</option><option value="7">7.ª categoría</option><option value="6">6.ª categoría</option><option value="5">5.ª categoría</option><option value="4">4.ª categoría</option><option value="3">3.ª categoría</option><option value="2">2.ª categoría</option><option value="1">1.ª categoría</option><option value="sin_categoria">Sin categoría / No sé</option>'
        const categoryFields = String(selectedService).toLowerCase() === 'padel' ? `<div class="booking-match-category-fields"><label>Categoría mínima<span class="field-help">Nivel mínimo aceptado para sumarse.</span><select id="booking-padel-category-min">${padelCategories}</select></label><label>Categoría máxima<span class="field-help">Nivel máximo aceptado para sumarse.</span><select id="booking-padel-category-max">${padelCategories}</select></label></div>` : ''
        box.innerHTML = `<label class="switch-line"><input id="booking-find-players" type="checkbox"><span>Buscar jugadores para esta reserva</span></label><div id="booking-find-players-fields" hidden><label class="booking-match-players-field">Cantidad de jugadores que ya juegan<span class="field-help">Incluye al organizador y a las personas que ya confirmaron.</span><input id="booking-match-current" type="number" min="1" max="${maxStarters}" value="1"></label><label class="booking-match-players-field">Cantidad de jugadores a buscar<span class="field-help">Titulares faltantes más los suplentes seleccionados.</span><input id="booking-match-needed" type="number" value="${Math.max(0, maxStarters - 1)}" readonly aria-readonly="true"></label>${substitutesAllowed ? `<fieldset class="substitutes-controls"><label class="switch-line switch-line-substitutes"><input id="booking-include-substitutes" type="checkbox"><span>Agregar suplentes</span></label><label id="booking-substitutes-field" hidden>Cantidad de suplentes<span class="field-help">Podés agregar hasta ${maxSubstitutes} suplentes.</span><input id="booking-match-substitutes" type="number" min="0" max="${maxSubstitutes}" value="${defaultSubstitutes}"></label></fieldset>` : ''}${categoryFields}<label>Modalidad de incorporación<select id="booking-match-mode">${Number(settings.allow_auto_join) ? '<option value="auto">Ingreso automático</option>' : ''}${Number(settings.allow_approval) ? '<option value="approval">Ingreso con aprobación</option>' : ''}</select></label><label>Modalidad de pago<select id="booking-match-payment">${paymentOptions}</select></label><label>Información adicional<textarea id="booking-match-description" maxlength="500" rows="3"></textarea></label></div>`
        const playerCard = document.querySelector('.wizard-player-card')
        if (adminMode && playerCard) {
            const playerHeading = playerCard.querySelector('.wizard-player-heading')
            const playerFields = playerCard.querySelector('.wizard-player-fields')
            const togglePlayerFields = document.createElement('button')
            togglePlayerFields.type = 'button'
            togglePlayerFields.className = 'button button-ghost button-small booking-player-toggle'
            togglePlayerFields.innerHTML = '<i class="fa-solid fa-chevron-down booking-player-toggle-arrow" aria-hidden="true"></i>'
            togglePlayerFields.setAttribute('aria-label', 'Cargar datos del cliente')
            togglePlayerFields.title = 'Cargar datos del cliente'
            togglePlayerFields.hidden = true
            togglePlayerFields.addEventListener('click', () => {
                const collapsed = playerCard.classList.toggle('is-collapsed')
                if (playerFields) playerFields.hidden = collapsed
                togglePlayerFields.innerHTML = collapsed ? '<i class="fa-solid fa-chevron-down booking-player-toggle-arrow" aria-hidden="true"></i>' : '<i class="fa-solid fa-chevron-up booking-player-toggle-arrow" aria-hidden="true"></i>'
                togglePlayerFields.setAttribute('aria-label', collapsed ? 'Cargar datos del cliente' : 'Ocultar datos del cliente')
                togglePlayerFields.title = collapsed ? 'Cargar datos del cliente' : 'Ocultar datos del cliente'
            })
            playerHeading?.appendChild(togglePlayerFields)
        }
        playerCard?.after(box)
        const paymentSelect = document.getElementById('booking-match-payment')
        if (paymentSelect && Number(settings.payment_mode_venue) === 1) paymentSelect.value = 'venue'
        const current = document.getElementById('booking-match-current')
        const needed = document.getElementById('booking-match-needed')
        if (adminMode && current) current.min = '0'
        const substitutesToggle = document.getElementById('booking-include-substitutes')
        const substitutes = document.getElementById('booking-match-substitutes')
        const substitutesField = document.getElementById('booking-substitutes-field')
        const updateNeeded = () => { const minimumCurrent = adminMode ? 0 : 1; const alreadyPlaying = Math.min(maxStarters, Math.max(minimumCurrent, Number(current.value || 0))); current.value = alreadyPlaying; const selectedSubstitutes = substitutesToggle?.checked ? Math.min(maxSubstitutes, Math.max(0, Number(substitutes?.value || 0))) : 0; if (substitutes) substitutes.value = selectedSubstitutes; needed.value = Math.max(0, maxStarters - alreadyPlaying + selectedSubstitutes) }
        current.addEventListener('input', updateNeeded)
        substitutes?.addEventListener('input', updateNeeded)
        substitutesToggle?.addEventListener('change', () => { if (substitutesField) substitutesField.hidden = !substitutesToggle.checked; if (substitutesToggle.checked && substitutes) substitutes.value = defaultSubstitutes; updateNeeded() })
        if (substitutesField) substitutesField.hidden = !substitutesToggle?.checked
        document.getElementById('booking-find-players').addEventListener('change', event => {
            const findPlayers = event.target.checked
            if (adminMode) {
                const hasClientData = Boolean(adminEmailInput?.value.trim() || document.getElementById('booking-name')?.value.trim() || document.getElementById('booking-phone')?.value.trim())
                current.value = hasClientData ? 1 : 0
                updateNeeded()
            }
            document.getElementById('booking-find-players-fields').hidden = !findPlayers
            if (adminMode && adminEmailInput) adminEmailInput.required = !findPlayers
            if (adminMode && playerCard) {
                const playerFields = playerCard.querySelector('.wizard-player-fields')
                const togglePlayerFields = playerCard.querySelector('.booking-player-toggle')
                playerCard.classList.toggle('is-collapsed', findPlayers)
                if (playerFields) playerFields.hidden = findPlayers
                if (togglePlayerFields) {
                    togglePlayerFields.hidden = !findPlayers
                    togglePlayerFields.innerHTML = '<i class="fa-solid fa-chevron-down booking-player-toggle-arrow" aria-hidden="true"></i>'
                    togglePlayerFields.setAttribute('aria-label', 'Cargar datos del cliente')
                    togglePlayerFields.title = 'Cargar datos del cliente'
                }
            }
        })
    }

    function matchOptions() {
        const toggle = document.getElementById('booking-find-players'); if (!toggle?.checked) return null
        const currentPlayers = Number(document.getElementById('booking-match-current')?.value || 0)
        const substitutes = document.getElementById('booking-include-substitutes')?.checked ? Number(document.getElementById('booking-match-substitutes')?.value || 0) : 0
        return { enabled: true, max_players: Number(document.getElementById('booking-match-needed')?.value || 0) + currentPlayers, max_starters: Number(document.getElementById('booking-match-current')?.max || 0), confirmed_players: currentPlayers, confirmed_starters: currentPlayers, max_substitutes: substitutes, requested_substitutes: substitutes, padel_category_min: document.getElementById('booking-padel-category-min')?.value || '', padel_category_max: document.getElementById('booking-padel-category-max')?.value || '', join_mode: document.getElementById('booking-match-mode')?.value || '', payment_mode: document.getElementById('booking-match-payment')?.value || 'organizer_deposit', description: document.getElementById('booking-match-description')?.value || '' }
    }

    function venuePaymentSelected() { return matchOptions()?.payment_mode === 'venue' }

    function splitName(fullName) { const parts = fullName.trim().split(/\s+/).filter(Boolean); return { first_name: parts.shift() || '', last_name: parts.join(' ') } }
    function escapeHtml(value) { return String(value ?? '').replace(/[&<>'"]/g, character => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#039;', '"': '&quot;' }[character])) }

    serviceButtons.forEach(button => button.addEventListener('click', () => {
        serviceButtons.forEach(item => { item.classList.remove('selected'); item.setAttribute('aria-checked', 'false') })
        button.classList.add('selected'); button.setAttribute('aria-checked', 'true'); selectedService = button.dataset.service; selectedField = ''; quote = null; updateStepContext()
        button.closest('[data-step="1"]').querySelector('.wizard-next').disabled = false
    }))
    serviceButtons.forEach(button => button.addEventListener('dblclick', () => { if (selectedService === button.dataset.service) showStep(2) }))
    document.querySelectorAll('.wizard-next').forEach(button => button.addEventListener('click', () => {
        if (Number(button.dataset.next) === 2 && !selectedService) return
        if (Number(button.dataset.next) === 3 && !date.value) { message(dateMessage, 'Seleccioná una fecha.', true); return }
        if (Number(button.dataset.next) === 4 && !selectedField) return
        if (Number(button.dataset.next) === 5 && (!from.value || !until.value)) return
        showStep(Number(button.dataset.next))
    }))
    document.querySelectorAll('.wizard-back').forEach(button => button.addEventListener('click', () => showStep(Number(button.dataset.back))))
    changeDateButton.addEventListener('click', () => { message(timeMessage, ''); changeDateButton.hidden = true; showStep(2); dateTrigger?.focus() })
    date.addEventListener('change', () => { if (dateTrigger) dateTrigger.querySelector('span').textContent = formatDate(date.value); selectedSlot('', ''); selectedField = ''; quote = null; message(dateMessage, '') })
    addQuincho?.addEventListener('change', () => { addonBox.hidden = !addQuincho.checked; if (addQuincho.checked) loadAddonSlots() })
    addonField?.addEventListener('change', loadAddonSlots)
    addonFrom?.addEventListener('change', () => { const slot = (addonFrom._slots || []).find(item => item.from === addonFrom.value); resetSelect(addonUntil, 'Hasta'); if (slot) { addonUntil.add(new Option(slot.until, slot.until)); addonUntil.value = slot.until; addonUntil.disabled = false } })

    const requestedService = new URLSearchParams(window.location.search).get('servicio')
    if (requestedService) {
        const requestedButton = serviceButtons.find(button => button.dataset.service === requestedService)
        if (requestedButton) {
            requestedButton.click()
            showStep(2)
        }
    }

    quoteButton.addEventListener('click', async () => {
        const findPlayers = document.getElementById('booking-find-players')?.checked === true
        const missingAdminClient = adminMode && !findPlayers && !adminEmailInput?.value.trim()
        if (!date.value || !selectedService || !selectedField || !from.value || !until.value || (!adminMode && (!document.getElementById('booking-name').value.trim() || !document.getElementById('booking-phone').value.trim())) || missingAdminClient) { message(formMessage, 'Completá los datos obligatorios. Para una reserva común indicá el email del cliente.', true); return }
        if (addQuincho?.checked && (!addonField.value || !addonFrom.value || !addonUntil.value)) { message(document.getElementById('addon-message'), 'Completá el horario del quincho adicional.', true); return }
        quoteButton.disabled = true; quoteButton.textContent = 'Calculando…'
        try {
            const additional = addQuincho?.checked ? { enabled: true, field_id: addonField.value, from: addonFrom.value, until: addonUntil.value } : null
            const result = await postJson(config.quoteUrl, { date: date.value, field_id: selectedField, from: from.value, until: until.value, additional, admin_mode: adminMode })
            quote = result.data
        step = 5; updateStepContext(); updateProgress()
            const name = document.getElementById('booking-name').value
            const selectedPaymentMode = document.getElementById('booking-match-payment')?.value || ''
            if (adminMode && (!findPlayers || selectedPaymentMode !== 'organizer_deposit')) quote.deposit = null
            const extra = additional ? `<div><dt>Quincho adicional</dt><dd>${escapeHtml(addonFrom.value)} a ${escapeHtml(addonUntil.value)}</dd></div>` : ''
            const discountSummary = Number(quote.discount_total || 0) > 0 ? `<div><dt>Precio original</dt><dd>${money(quote.original_total)}</dd></div><div><dt>Descuento para tu cuenta</dt><dd class="booking-discount">- ${money(quote.discount_total)}</dd></div>` : ''
            summary.innerHTML = `<dl><div><dt>Servicio</dt><dd>${escapeHtml(quote.field.service_name || selectedService)}</dd></div><div><dt>Cancha o espacio</dt><dd>${escapeHtml(quote.field.name)}</dd></div><div><dt>Fecha</dt><dd>${date.value.split('-').reverse().join('/')}</dd></div><div><dt>Horario</dt><dd>${from.value} a ${until.value}</dd></div>${extra}<div><dt>Jugador</dt><dd>${escapeHtml(name)}</dd></div><div><dt>Total</dt><dd>${money(quote.total)}</dd></div>${quote.deposit !== null ? `<div><dt>Seña (${quote.deposit_rate}%)</dt><dd>${money(quote.deposit)}</dd></div>` : ''}</dl>`
            const selectedMatch = matchOptions()
            if (selectedMatch) {
                const totalRow = Array.from(summary.querySelectorAll('dl > div')).find(row => row.querySelector('dt')?.textContent.trim() === 'Total')
                if (totalRow) {
                    totalRow.querySelector('dt').textContent = 'Total del partido'
                    totalRow.insertAdjacentHTML('afterend', `<div><dt>Total por jugador</dt><dd>${money(quote.total / Math.max(1, Number(selectedMatch.max_players || 1)))}</dd></div><div><dt>Modalidad de pago</dt><dd>${selectedMatch.payment_mode === 'venue' ? 'Todos pagan en la cancha' : 'El organizador paga la seña'}</dd></div>`)
                }
            }
            if (discountSummary) summary.querySelector('dl')?.insertAdjacentHTML('beforeend', discountSummary)
            summaryScreen.querySelector('.booking-summary-conditions').textContent = 'El importe y la disponibilidad fueron calculados por el servidor. La reserva se crea únicamente al iniciar el pago.'
            formScreen.hidden = true; summaryScreen.hidden = false; if (aside) aside.hidden = true; if (myBookings) myBookings.hidden = true; summaryError.hidden = true
        } catch (error) { message(formMessage, error.message || 'No pudimos obtener el resumen. Intentá nuevamente.', true) }
        quoteButton.disabled = false; quoteButton.innerHTML = 'Ver resumen <span aria-hidden="true">→</span>'
    })

    confirmButton.addEventListener('click', event => {
        if (!adminMode && !venuePaymentSelected()) event.stopImmediatePropagation()
        if (!quote) return
        if (adminMode) return
        if (venuePaymentSelected()) return
        paymentSummary.innerHTML = summary.innerHTML
        paymentTerms.checked = false
        message(paymentError, '')
        summaryScreen.hidden = true
        paymentPrepScreen.hidden = false
        if (aside) aside.hidden = true
        if (myBookings) myBookings.hidden = true
    })

    confirmButton.addEventListener('click', async () => {
        if (!quote) return
        const venuePayment = venuePaymentSelected()
        if (adminMode) {
            const findPlayers = document.getElementById('booking-find-players')?.checked === true
            const email = adminEmailInput?.value.trim() || ''
            if (!findPlayers && !email) { message(summaryError, 'Indicá el email del cliente o marcá «Buscar jugadores para esta reserva».', true); return }
            confirmButton.disabled = true; confirmButton.textContent = 'Creando la reserva…'
            try {
                const name = splitName(document.getElementById('booking-name').value)
                const additional = addQuincho?.checked ? { enabled: true, fecha: date.value, cancha: addonField.value, horarioDesde: addonFrom.value, horarioHasta: addonUntil.value } : null
                const result = await postJson(`${new URL('../../saveAdminBooking', config.createUrl).toString()}`, { admin_mode: true, buscarJugadores: findPlayers, booking: { fecha: date.value, cancha: selectedField, horarioDesde: from.value, horarioHasta: until.value, nombre: document.getElementById('booking-name').value.trim(), first_name: name.first_name, last_name: name.last_name, telefono: document.getElementById('booking-phone').value.trim(), localidad: document.getElementById('booking-locality').value.trim(), email, monto: quote.total, metodoDePago: 'Administrativo', descripcion: findPlayers ? 'Reserva para partido abierto.' : 'Reserva administrativa.', additionalQuincho: additional, matchOptions: matchOptions() } })
                const bookingId = result.data?.bookingId
                if (!bookingId) throw new Error('La reserva se creó, pero no pudimos continuar.')
                const targetUrl = findPlayers ? `${new URL('../../admin/portal?section=partidos', config.createUrl).toString()}` : `${new URL('../../admin/portal?section=reservas', config.createUrl).toString()}`
                if (window.parent && window.parent !== window) window.parent.location.href = targetUrl
                else window.location.href = targetUrl
            } catch (error) { confirmButton.disabled = false; confirmButton.textContent = 'Confirmar reserva'; message(summaryError, error.message || 'No pudimos crear la reserva. Intentá nuevamente.', true) }
            return
        }
        if (!venuePayment && !config.testMode && (!config.publicKeyMp || !window.MercadoPago)) { message(summaryError, 'Mercado Pago todavía no está configurado. La reserva no fue creada.', true); return }
        confirmButton.disabled = true; confirmButton.textContent = 'Preparando el pago…'
        try {
            const name = splitName(document.getElementById('booking-name').value)
            const additional = addQuincho?.checked ? { enabled: true, fecha: date.value, cancha: addonField.value, horarioDesde: addonFrom.value, horarioHasta: addonUntil.value } : null
            const result = await postJson(config.createUrl, { booking: { fecha: date.value, cancha: selectedField, horarioDesde: from.value, horarioHasta: until.value, nombre: document.getElementById('booking-name').value.trim(), first_name: name.first_name, last_name: name.last_name, telefono: document.getElementById('booking-phone').value.trim(), localidad: document.getElementById('booking-locality').value.trim(), metodoDePago: venuePayment ? 'En cancha' : 'Mercado Pago', additionalQuincho: additional, matchOptions: matchOptions() } })
            const prefs = result.data || {}
            pendingPayment = {
                bookingId: prefs.bookingId || null,
                preferenceIdParcial: prefs.preferenceIdParcial || null,
                preferenceIdTotal: prefs.preferenceIdTotal || null,
                fecha: date.value,
                cancha: selectedField,
                horarioDesde: from.value,
                horarioHasta: until.value,
                telefono: document.getElementById('booking-phone').value.trim(),
            }
            summaryScreen.hidden = true; resultScreen.hidden = false; resultScreen.querySelector('#booking-result-title').textContent = 'Reserva pendiente de pago'; resultScreen.querySelector('#booking-result-message').textContent = 'La reserva fue creada y quedó pendiente de confirmación del pago.'; if (aside) aside.hidden = true; if (myBookings) myBookings.hidden = true
            if (prefs.venuePayment) {
                resultScreen.querySelector('#booking-result-title').textContent = 'Reserva confirmada'
                resultScreen.querySelector('#booking-result-message').textContent = 'La reserva quedó confirmada. Cada jugador abona su parte en la cancha.'
                payment.hidden = true
                return
            }
            if (prefs.testMode) {
                resultScreen.querySelector('#booking-result-title').textContent = 'Reserva confirmada';
                resultScreen.querySelector('#booking-result-message').textContent = 'La reserva se confirmó correctamente en modo prueba. No se inició ningún pago.';
                payment.hidden = true;
                return;
            }
            payment.hidden = false; payment.innerHTML = '<p>Elegí una modalidad de pago:</p><div id="player-mp-partial"></div><div id="player-mp-total"></div>'
            const mp = new MercadoPago(config.publicKeyMp, { locale: 'es-AR' }); mp.checkout({ preference: { id: prefs.preferenceIdParcial }, render: { container: '#player-mp-partial', label: 'Pagar seña' } }); mp.checkout({ preference: { id: prefs.preferenceIdTotal }, render: { container: '#player-mp-total', label: 'Pagar total' } })
        } catch (error) { confirmButton.disabled = false; confirmButton.textContent = 'Confirmar reserva →'; message(summaryError, error.message || 'No pudimos procesar la reserva. Intentá nuevamente.', true) }
    })

    paymentBack.addEventListener('click', () => { paymentPrepScreen.hidden = true; summaryScreen.hidden = false })
    payButton.addEventListener('click', async () => {
        if (!quote) return
        if (!paymentTerms.checked) { message(paymentError, 'Aceptá las normas y condiciones para continuar.', true); return }
        if (!config.testMode && (!config.publicKeyMp || !window.MercadoPago)) { message(paymentError, 'Mercado Pago todavía no está configurado. La reserva no fue creada.', true); return }
        payButton.disabled = true; payButton.textContent = 'Preparando tu reserva y el pago…'
        try {
            const name = splitName(document.getElementById('booking-name').value)
            const additional = addQuincho?.checked ? { enabled: true, fecha: date.value, cancha: addonField.value, horarioDesde: addonFrom.value, horarioHasta: addonUntil.value } : null
            const result = await postJson(config.createUrl, { booking: { fecha: date.value, cancha: selectedField, horarioDesde: from.value, horarioHasta: until.value, nombre: document.getElementById('booking-name').value.trim(), first_name: name.first_name, last_name: name.last_name, telefono: document.getElementById('booking-phone').value.trim(), localidad: document.getElementById('booking-locality').value.trim(), metodoDePago: 'Mercado Pago', additionalQuincho: additional, matchOptions: matchOptions() } })
            const prefs = result.data || {}
            pendingPayment = { bookingId: prefs.bookingId || null, preferenceIdParcial: prefs.preferenceIdParcial || null, preferenceIdTotal: prefs.preferenceIdTotal || null, fecha: date.value, cancha: selectedField, horarioDesde: from.value, horarioHasta: until.value, telefono: document.getElementById('booking-phone').value.trim() }
            paymentPrepScreen.hidden = true; resultScreen.hidden = false; resultScreen.querySelector('#booking-result-title').textContent = 'Reserva pendiente de pago'; resultScreen.querySelector('#booking-result-message').textContent = 'La reserva fue creada y quedó pendiente de confirmación del pago.'; if (aside) aside.hidden = true; if (myBookings) myBookings.hidden = true
            if (prefs.testMode) { resultScreen.querySelector('#booking-result-title').textContent = 'Reserva confirmada'; resultScreen.querySelector('#booking-result-message').textContent = 'La reserva se confirmó correctamente en modo prueba. No se inició ningún pago.'; payment.hidden = true; return }
            payment.hidden = false; payment.innerHTML = '<p>Elegí una modalidad de pago:</p><div id="player-mp-partial"></div><div id="player-mp-total"></div>'
            const mp = new MercadoPago(config.publicKeyMp, { locale: 'es-AR' }); mp.checkout({ preference: { id: prefs.preferenceIdParcial }, render: { container: '#player-mp-partial', label: 'Pagar seña' } }); mp.checkout({ preference: { id: prefs.preferenceIdTotal }, render: { container: '#player-mp-total', label: 'Pagar total' } })
        } catch (error) { payButton.disabled = false; payButton.textContent = 'Pagar con Mercado Pago'; message(paymentError, error.message || 'No pudimos preparar el pago. Intentá nuevamente.', true) }
    })

    function showForm() { resultScreen.hidden = true; paymentPrepScreen.hidden = true; summaryScreen.hidden = true; formScreen.hidden = false; if (aside) aside.hidden = false; if (myBookings) myBookings.hidden = false }
    function showBookingsOnly() {
        if (!myBookings || window.location.hash !== '#mis-reservas') return
        formScreen.hidden = true; summaryScreen.hidden = true; paymentPrepScreen.hidden = true; resultScreen.hidden = true
        if (aside) aside.hidden = true
        myBookings.hidden = false
        window.requestAnimationFrame(() => myBookings.scrollIntoView({ behavior: 'smooth', block: 'start' }))
    }
    document.getElementById('booking-back').addEventListener('click', showForm)
    document.getElementById('booking-result-edit').addEventListener('click', async event => {
        if (!pendingPayment || !cancelUrl) { showForm(); return }
        const button = event.currentTarget
        button.disabled = true
        button.textContent = 'Cancelando reserva…'
        try {
            await postJson(cancelUrl, pendingPayment)
            pendingPayment = null
            payment.hidden = true
            showForm()
        } catch (error) {
            button.disabled = false
            button.textContent = 'Cancelar reserva y volver'
            resultScreen.querySelector('#booking-result-message').textContent = error.message || 'No se pudo cancelar la reserva. Intentá nuevamente.'
        }
    })
    window.addEventListener('hashchange', showBookingsOnly)
    enforceActiveScreen()
    showBookingsOnly()
    if (window.location.hash !== '#mis-reservas') serviceButtons[0]?.focus()
}())
