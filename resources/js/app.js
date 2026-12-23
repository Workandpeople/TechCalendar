import { initDossierMailStatus } from './dossier-mail-status';
import { bindMapboxAddress } from './mapbox-address';
import { initLotReportExports } from './lot-report-exports';
import { initOnSiteReports, initOnSiteReportDrafts } from './tech-on-site-report';
import { initTechnicianIncidentNotifications } from './technician-incident-notifications';
import { initIncidentStatuses } from './incident-status';
import { initAppointmentChangeReviews } from './appointment-change-reviews';
import { cofracLabel } from './cofrac-label';
import { initSidebar } from './sidebar';
import { initSidebarSections } from './sidebar-sections';
import { initBookingPendingCounts } from './booking-pending-count';
import { initBookingDossierDialog } from './booking-dossier-dialog';
import { initDossierGlobalPlus } from './dossier-global-plus';
import { updateGlobalPlusSubmit } from './global-plus-form';
import { initGlobalPlusInstallerLookup } from './global-plus-installer-lookup';
import { initGlobalPlusCatalogMappings } from './global-plus-catalog-mapping';
import { initPortalDossierProcessing } from './portal-dossier-processing';
import { initDossierComments } from './dossier-comments';
import { initDossierMapPreview } from './dossier-map-preview';
import { initDossierList } from './dossier-list';
import { initCapceeOrganisation } from './capcee-organisation';
import { initFilterLists } from './filter-list';
import { initDossierDetail } from './dossier-detail';
import { initDossierDocuments } from './dossier-documents';
import { initDossierSms } from './dossier-sms';
import { commentHtml, commentText, initCommentMarkup } from './comment-markup';
import { initCapceeReports } from './capcee-reports';
import { initSelectMenus } from './select-menu';
import { initDossierService } from './dossier-service';
import { initDossierMail } from './dossier-mail';
import { initDossierAddress, initCreationAddress } from './dossier-address';
import { initDossierCreation } from './dossier-creation';
import { initMultiSelects } from './multi-select';
import { initDocumentUploadLimits } from './document-upload-limit';
import { initDocumentUploads, uploadLotDocuments } from './document-upload';
import { initBookingDossierSummary } from './booking-dossier-summary';
import { initCommentExcerpts } from './comment-excerpts';
import { initCommentEditors } from './comment-editor';
import { createBookingTravelTooltip } from './booking-travel-tooltip';
import { initAdminSettings } from './admin-settings';
import { confirmForcedPlacement } from './booking-force-placement';
import { initBetaFeedback } from './beta-feedback';
import { requestAppointmentPlacement, confirmAppointmentAction, initAppointmentAssignments } from './appointment-placement';
import { initAppointmentReschedule } from './appointment-reschedule';
import { createAppointmentTooltip } from './appointment-tooltip';
import * as appointmentDateTime from './appointment-date-time';
import { initDatePickers } from './date-picker';
import { initMymarPending } from './mymar-pending';
import { initMymarActions } from './mymar-actions';
import { initMymarReschedule } from './mymar-reschedule';
import { readApiJson } from './api-response';
import { createBookingPlacementForm } from './booking-placement-form';
import { filterBookingCompanies, renderCompanyOptions } from './booking-company-filter';
import { createLotWorkspace } from './lot-workspace';
import { initLotFollowUpPreviews } from './lot-follow-up-preview';
import { offerLinkedLotBooking } from './linked-lot-booking';
import { initLotDossierMembership } from './lot-dossier-membership';
import { initLotServiceReplacement } from './lot-service-replacement';

window.TechCalendarHttp = { readJson: readApiJson, uploadLotDocuments };
window.TechCalendarLabels = { cofrac: cofracLabel };
window.TechCalendarComments = { html: commentHtml, text: commentText };
window.TechCalendarBookingTravel = { create: createBookingTravelTooltip };
window.TechCalendarBookingForce = { confirm: confirmForcedPlacement };
window.TechCalendarAppointments = { request: requestAppointmentPlacement, confirm: confirmAppointmentAction };
window.TechCalendarAppointmentTooltip = { create: createAppointmentTooltip };
window.TechCalendarDateTime = appointmentDateTime;
window.TechCalendarBookingCompanies = { filter: filterBookingCompanies, renderOptions: renderCompanyOptions };
window.TechCalendarLot = createLotWorkspace();
window.TechCalendarMapbox = { bindAddress: bindMapboxAddress };
window.TechCalendarGlobalPlus = { updateSubmit: updateGlobalPlusSubmit };
window.TechCalendarLinkedLotBooking = offerLinkedLotBooking;
document.querySelectorAll('[data-lot-follow-up-preview]').forEach(panel => {
    window.TechCalendarLot.open(panel, { follow_up_url: panel.dataset.url, notes_only: panel.hasAttribute('data-notes-only') });
});
initAppointmentAssignments();
initAppointmentReschedule();
initCommentMarkup();
initCommentExcerpts();
initCommentEditors();

initSidebar();
initSidebarSections();
initBookingPendingCounts();
initBookingDossierDialog();
initDossierGlobalPlus();
initGlobalPlusInstallerLookup();
initGlobalPlusCatalogMappings();
initDossierComments();
initDossierMapPreview();
initMultiSelects();
initDossierList();
initCapceeOrganisation();
initFilterLists();
initPortalDossierProcessing();
initDossierDetail();
initLotFollowUpPreviews();
initLotDossierMembership();
initLotServiceReplacement();
initDossierDocuments();
initDocumentUploadLimits();
initDocumentUploads();
initBookingDossierSummary();
initDossierSms();
initCapceeReports();
initSelectMenus();
initDossierService();
initDossierMail();
initDossierMailStatus();
initLotReportExports();
initOnSiteReports();
initIncidentStatuses();
initAppointmentChangeReviews();
initOnSiteReportDrafts();
initTechnicianIncidentNotifications();
initDossierAddress();
initCreationAddress();
initDossierCreation();
initAdminSettings();
initBetaFeedback();
initDatePickers();
initMymarPending();
window.CofracMymarActions = initMymarActions(document, window);
initMymarReschedule(document, window);

const reverbConfig = {
    key: window.TechCalendarReverbConfig?.key || import.meta.env.VITE_REVERB_APP_KEY,
    host: window.TechCalendarReverbConfig?.host || import.meta.env.VITE_REVERB_HOST || window.location.hostname,
    port: window.TechCalendarReverbConfig?.port || import.meta.env.VITE_REVERB_PORT,
    scheme: window.TechCalendarReverbConfig?.scheme || import.meta.env.VITE_REVERB_SCHEME || window.location.protocol.replace(':', ''),
};

const safeJsonParse = (value, fallback = null) => {
    if (value && typeof value === 'object') {
        return value;
    }

    try {
        return JSON.parse(value);
    } catch (error) {
        return fallback;
    }
};

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

const reverbSocketUrl = () => {
    if (!reverbConfig.key || !reverbConfig.host) {
        return null;
    }

    const usesTls = ['https', 'wss'].includes(String(reverbConfig.scheme));
    const protocol = usesTls ? 'wss' : 'ws';
    const port = reverbConfig.port ? `:${reverbConfig.port}` : '';

    return `${protocol}://${reverbConfig.host}${port}/app/${encodeURIComponent(reverbConfig.key)}?protocol=7&client=techcalendar&version=1.0&flash=false`;
};

const subscribePrivateReverbChannel = (channelName, eventName, callback, options = {}) => {
    const url = reverbSocketUrl();

    if (!url || typeof WebSocket === 'undefined') {
        options.onError?.(new Error('Reverb websocket unavailable.'));
        return { unsubscribe: () => {} };
    }

    const privateChannelName = channelName.startsWith('private-') ? channelName : `private-${channelName}`;
    let socket = null;
    let closedByClient = false;

    const subscribe = async (socketId) => {
        const response = await fetch('/broadcasting/auth', {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
            },
            body: JSON.stringify({
                socket_id: socketId,
                channel_name: privateChannelName,
            }),
        });

        if (!response.ok) {
            throw new Error('Broadcast auth failed.');
        }

        const auth = await response.json();

        if (closedByClient || socket?.readyState !== WebSocket.OPEN) return;

        socket?.send(JSON.stringify({
            event: 'pusher:subscribe',
            data: {
                auth: auth.auth,
                channel: privateChannelName,
                ...(auth.channel_data ? { channel_data: auth.channel_data } : {}),
            },
        }));
    };

    socket = new WebSocket(url);
    options.onState?.('connecting');

    socket.addEventListener('open', () => {
        options.onState?.('connected');
    });

    socket.addEventListener('message', async (message) => {
        if (closedByClient) return;
        const envelope = safeJsonParse(message.data, {});
        const payload = safeJsonParse(envelope.data, envelope.data || {});

        if (envelope.event === 'pusher:ping') {
            socket.send(JSON.stringify({ event: 'pusher:pong', data: {} }));
            return;
        }

        if (envelope.event === 'pusher:connection_established') {
            try {
                await subscribe(payload?.socket_id);
            } catch (error) {
                if (!closedByClient) options.onError?.(error);
            }

            return;
        }

        if (envelope.event === 'pusher:error') {
            options.onError?.(new Error(payload?.message || 'Reverb error.'));
            return;
        }

        if (envelope.channel !== privateChannelName) {
            return;
        }

        if (envelope.event === 'pusher_internal:subscription_succeeded') {
            options.onState?.('subscribed');
            return;
        }

        const expectedNames = new Set([eventName, `.${eventName}`]);

        if (!expectedNames.has(envelope.event)) {
            return;
        }

        callback(payload);
    });

    socket.addEventListener('close', () => {
        options.onState?.(closedByClient ? 'closed' : 'disconnected');
    });

    socket.addEventListener('error', () => {
        if (!closedByClient) options.onError?.(new Error('Reverb websocket error.'));
    });

    return {
        unsubscribe: () => {
            closedByClient = true;
            socket?.close();
        },
    };
};

window.TechCalendarReverb = {
    subscribePrivate: subscribePrivateReverbChannel,
};

const fieldLabel = (field) => {
    const explicitLabel = field.getAttribute('data-label');
    const label = explicitLabel
        || document.querySelector(`label[for="${field.id}"]`)?.textContent
        || field.closest('label')?.textContent
        || field.name
        || 'Ce champ';

    return label.trim().replace(/\s+/g, ' ');
};

const visibleForValidation = (element) => {
    if (element.disabled) return false;
    if (element.type === 'hidden') return false;
    if (element.closest('.hidden')) return false;

    return true;
};

const ensureMessageElement = (field) => {
    if (field.dataset.validationMessageId) {
        return document.getElementById(field.dataset.validationMessageId);
    }

    const message = document.createElement('p');
    message.className = 'gc-field-message hidden';
    message.id = `validation-message-${Math.random().toString(36).slice(2)}`;
    field.dataset.validationMessageId = message.id;
    field.insertAdjacentElement('afterend', message);

    return message;
};

const ensureGroupMessageElement = (group) => {
    if (group.dataset.validationMessageId) {
        return document.getElementById(group.dataset.validationMessageId);
    }

    const message = document.createElement('p');
    message.className = 'gc-field-message hidden';
    message.id = `validation-message-${Math.random().toString(36).slice(2)}`;
    group.dataset.validationMessageId = message.id;
    group.insertAdjacentElement('afterend', message);

    return message;
};

const setFieldState = (field, isValid, message = '', showValidState = false) => {
    const messageElement = ensureMessageElement(field);

    field.classList.toggle('is-invalid', !isValid && message !== '');
    field.classList.toggle('is-valid', isValid && showValidState);

    messageElement.textContent = message;
    messageElement.classList.toggle('hidden', message === '');
    messageElement.classList.toggle('is-valid', isValid);
};

const validatePasswordRules = (password) => ({
    length: password.length >= 8,
    uppercase: /[A-Z]/.test(password),
    lowercase: /[a-z]/.test(password),
    number: /\d/.test(password),
});

const renderPasswordRules = (field) => {
    if (!field.matches('[data-password-rules]')) return;

    let container = field.parentElement?.querySelector('[data-password-rule-list]');

    if (!container) {
        container = document.createElement('div');
        container.className = 'gc-password-rules';
        container.dataset.passwordRuleList = 'true';
        field.insertAdjacentElement('afterend', container);
    }

    const rules = validatePasswordRules(field.value);
    const labels = {
        length: '8 caracteres minimum',
        uppercase: 'Au moins une majuscule',
        lowercase: 'Au moins une minuscule',
        number: 'Au moins un chiffre',
    };

    container.innerHTML = Object.entries(labels)
        .map(([rule, label]) => `
            <div class="gc-password-rule ${rules[rule] ? 'is-valid' : 'is-invalid'}">
                ${rules[rule] ? 'OK' : 'A faire'} - ${label}
            </div>
        `)
        .join('');
};

const fieldError = (field, form) => {
    if (!visibleForValidation(field)) return '';

    const label = fieldLabel(field);
    const value = field.value.trim();

    if (field.required && value === '') {
        return `${label} est obligatoire.`;
    }

    if (value === '') return '';

    if (field.type === 'email' && !field.validity.valid) {
        return 'Renseigne une adresse email valide.';
    }

    if (field.type === 'number') {
        const numericValue = Number(value);

        if (Number.isNaN(numericValue)) {
            return `${label} doit etre un nombre.`;
        }

        if (field.min !== '' && numericValue < Number(field.min)) {
            return `${label} doit etre au minimum ${field.min}.`;
        }

        if (field.max !== '' && numericValue > Number(field.max)) {
            return `${label} doit etre au maximum ${field.max}.`;
        }
    }

    if (field.maxLength > -1 && value.length > field.maxLength) {
        return `${label} ne doit pas depasser ${field.maxLength} caracteres.`;
    }

    if (field.matches('[data-password-rules]')) {
        const rules = validatePasswordRules(value);

        if (!Object.values(rules).every(Boolean)) {
            return 'Le mot de passe ne respecte pas toutes les regles.';
        }
    }

    if (field.name === 'password_confirmation') {
        const password = form.querySelector('input[name="password"]');

        if (password && value !== password.value) {
            return 'La confirmation doit etre identique au mot de passe.';
        }
    }

    return '';
};

const checkboxGroupError = (group) => {
    if (group.dataset.validateHiddenGroup === 'true') {
        if (group.closest('.tech-only-fields.hidden')) return '';
    } else if (!visibleForValidation(group)) {
        return '';
    }

    const checkedCount = group.querySelectorAll('input[type="checkbox"]:checked').length;
    const label = group.dataset.validationLabel || 'Cette selection';

    return checkedCount > 0 ? '' : `${label} est obligatoire.`;
};

const setGroupState = (group, isValid, message = '') => {
    const messageElement = ensureGroupMessageElement(group);

    group.classList.toggle('is-invalid', !isValid && message !== '');
    messageElement.textContent = message;
    messageElement.classList.toggle('hidden', message === '');
};

const validateForm = (form, showErrors = false) => {
    const fields = Array.from(form.querySelectorAll('input, select, textarea'))
        .filter((field) => !['button', 'submit', 'reset', 'checkbox', 'radio'].includes(field.type));
    const checkboxGroups = Array.from(form.querySelectorAll('[data-required-checkbox-group]'));
    let isValid = true;

    fields.forEach((field) => {
        renderPasswordRules(field);

        const error = fieldError(field, form);
        const shouldShow = showErrors || field.dataset.touched === '1';

        if (error !== '') {
            isValid = false;
        }

        setFieldState(field, error === '', shouldShow ? error : '', shouldShow && field.value.trim() !== '');
    });

    checkboxGroups.forEach((group) => {
        const error = checkboxGroupError(group);

        if (error !== '') {
            isValid = false;
        }

        setGroupState(group, error === '', showErrors || group.dataset.touched === '1' ? error : '');
    });

    Array.from(form.elements).filter((field) => field.type === 'submit').forEach((button) => {
        button.disabled = !isValid;
    });

    return isValid;
};

const initValidatedForms = () => {
    document.querySelectorAll('form[data-validate-form]').forEach((form) => {
        form.noValidate = true;
        const refresh = (showErrors = false) => validateForm(form, showErrors);

        form.addEventListener('input', (event) => {
            event.target.dataset.touched = '1';
            refresh();
        });

        form.addEventListener('change', (event) => {
            event.target.dataset.touched = '1';
            event.target.closest('[data-required-checkbox-group]')?.setAttribute('data-touched', '1');
            refresh();
        });

        form.addEventListener('submit', (event) => {
            if (!refresh(true)) {
                event.preventDefault();
                form.querySelector('.is-invalid, .gc-validation-group.is-invalid')?.scrollIntoView({
                    behavior: 'smooth',
                    block: 'center',
                });
            }
        });

        refresh();
    });
};

document.addEventListener('DOMContentLoaded', initValidatedForms);

window.TechCalendarForms = {
    refresh: (form) => validateForm(form, false),
    refreshAll: initValidatedForms,
};
window.TechCalendarPlacementForm = { create: createBookingPlacementForm };
