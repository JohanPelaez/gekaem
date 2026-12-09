import { csrfFetch } from './csrfFetch.js';

const WOMPI_FIELD_LABELS = {
    number: 'Número de tarjeta',
    cvc: 'Código de seguridad (CVC)',
    exp_month: 'Mes de expiración',
    exp_year: 'Año de expiración',
    card_holder: 'Nombre del titular',
};

const WOMPI_ERROR_TRANSLATIONS = [
    [/valid card number|invalid.*number|luhn/i, 'El número de tarjeta no es válido.'],
    [/cvc|security code/i, 'El código CVC debe tener 3 o 4 dígitos válidos.'],
    [/exp_month|month/i, 'El mes de expiración debe ser válido (01 a 12).'],
    [/exp_year|year|expired/i, 'El año de expiración no es válido o la tarjeta está vencida.'],
    [/card_holder|holder/i, 'Ingresa el nombre del titular tal como figura en la tarjeta (mínimo 5 caracteres).'],
    [/unauthorized|invalid.*key|public.*key/i, 'Error de autenticación con la llave pública de Wompi.'],
];

function translateWompiMessage(raw) {
    const text = String(raw ?? '').trim();
    if (!text) return '';

    for (const [pattern, spanish] of WOMPI_ERROR_TRANSLATIONS) {
        if (pattern.test(text)) {
            return spanish;
        }
    }

    return text;
}

function extractWompiErrorMessage(data) {
    const messagesObj = data?.error?.messages;

    if (messagesObj && typeof messagesObj === 'object') {
        const parts = [];
        for (const [field, msgs] of Object.entries(messagesObj)) {
            const label = WOMPI_FIELD_LABELS[field] || field;
            const list = Array.isArray(msgs) ? msgs : [msgs];
            const translated = list
                .map((item) => translateWompiMessage(item))
                .filter(Boolean);
            if (translated.length > 0) {
                parts.push(`${label}: ${translated.join(' ')}`);
            }
        }
        if (parts.length > 0) {
            return parts.join(' · ');
        }
    }

    if (data?.error?.reason) {
        return translateWompiMessage(data.error.reason);
    }

    if (data?.error?.type) {
        return translateWompiMessage(data.error.type);
    }

    if (data?.message) {
        return String(data.message);
    }

    return 'No fue posible tokenizar la tarjeta con Wompi. Verifica los datos e intenta nuevamente.';
}

/**
 * Obtiene los tokens de aceptación legal, enlaces PDF, llave pública y URL base de Wompi desde el backend.
 */
export async function fetchWompiAcceptance(endpoint = '/billing/wompi/acceptance') {
    const res = await csrfFetch(endpoint, {
        method: 'GET',
    });

    const data = await res.json().catch(() => ({}));

    if (!res.ok) {
        throw new Error(
            data?.message || 'No fue posible obtener los términos legales de Wompi. Intenta nuevamente.'
        );
    }

    return {
        public_key: data.public_key ?? '',
        base_url: data.base_url ?? '',
        acceptance_token: data.acceptance_token ?? '',
        acceptance_permalink: data.acceptance_permalink ?? '',
        personal_auth_token: data.personal_auth_token ?? '',
        personal_auth_permalink: data.personal_auth_permalink ?? '',
    };
}

/**
 * Tokeniza la tarjeta directamente desde el navegador contra el API de Wompi (PCI-DSS).
 * Nunca envía número de tarjeta ni CVC al servidor de gipPyme.
 */
export async function tokenizeCardWithWompi({
    baseUrl,
    publicKey,
    number,
    cvc,
    expMonth,
    expYear,
    cardHolder,
}) {
    const cleanBaseUrl = String(baseUrl ?? '').replace(/\/+$/, '');
    const cleanPublicKey = String(publicKey ?? '').trim();

    if (!cleanBaseUrl || !cleanPublicKey) {
        throw new Error('Configuración de Wompi incompleta. Recarga la ventana e intenta nuevamente.');
    }

    const cleanNumber = String(number ?? '').replace(/\s+/g, '');
    const cleanCvc = String(cvc ?? '').trim();
    const digitsMonth = String(expMonth ?? '').replace(/\D/g, '');
    const twoDigitMonth = digitsMonth.padStart(2, '0').slice(-2);
    const digitsYear = String(expYear ?? '').replace(/\D/g, '');
    const twoDigitYear = digitsYear.slice(-2);
    const cleanHolder = String(cardHolder ?? '').trim();

    if (cleanNumber.length < 13 || cleanNumber.length > 19) {
        throw new Error('El número de tarjeta debe contener entre 13 y 19 dígitos.');
    }

    const monthInt = Number.parseInt(twoDigitMonth, 10);
    if (Number.isNaN(monthInt) || monthInt < 1 || monthInt > 12) {
        throw new Error('El mes de expiración debe estar entre 01 y 12.');
    }

    if (twoDigitYear.length !== 2) {
        throw new Error('Ingresa un año de expiración válido (AA o AAAA).');
    }

    if (cleanCvc.length < 3 || cleanCvc.length > 4) {
        throw new Error('El código CVC debe tener 3 o 4 dígitos.');
    }

    if (cleanHolder.length < 3) {
        throw new Error('Ingresa el nombre completo del titular tal como figura en la tarjeta.');
    }

    const res = await fetch(`${cleanBaseUrl}/tokens/cards`, {
        method: 'POST',
        headers: {
            Authorization: `Bearer ${cleanPublicKey}`,
            'Content-Type': 'application/json',
        },
        body: JSON.stringify({
            number: cleanNumber,
            cvc: cleanCvc,
            exp_month: twoDigitMonth,
            exp_year: twoDigitYear,
            card_holder: cleanHolder,
        }),
    });

    const data = await res.json().catch(() => ({}));

    if (!res.ok || data?.status !== 'CREATED' || !data?.data?.id) {
        throw new Error(extractWompiErrorMessage(data));
    }

    return {
        card_token: data.data.id,
        card_brand: data.data.brand,
        card_last_four: data.data.last_four,
        card_exp_month: data.data.exp_month,
        card_exp_year: data.data.exp_year,
    };
}

function sleep(ms) {
    return new Promise((resolve) => setTimeout(resolve, ms));
}

/**
 * Consulta periódicamente el estado de una transacción de Wompi en el backend hasta que salga de PENDING.
 */
export async function pollBillingTransaction(
    transactionId,
    { maxAttempts = 12, intervalMs = 2000 } = {}
) {
    let lastResult = {
        transaction_id: transactionId,
        status: 'PENDING',
        message: 'La transacción sigue en verificación por Wompi.',
        status_message: 'La transacción sigue en verificación por Wompi.',
        planQuotas: null,
        subscription_status: null,
    };

    for (let attempt = 1; attempt <= maxAttempts; attempt++) {
        try {
            const res = await csrfFetch(`/billing/transactions/${transactionId}/status`, {
                method: 'GET',
            });

            const data = await res.json().catch(() => ({}));

            if (res.ok && data?.status) {
                lastResult = {
                    transaction_id: data.transaction_id ?? transactionId,
                    status: data.status,
                    message: data.message || lastResult.message,
                    status_message: data.status_message || data.message || lastResult.status_message,
                    planQuotas: data.planQuotas ?? null,
                    subscription_status: data.subscription_status ?? null,
                };

                if (data.status !== 'PENDING') {
                    return lastResult;
                }
            }
        } catch {
            // Reintentar en el siguiente ciclo ante intermitencias de red
        }

        if (attempt < maxAttempts) {
            await sleep(intervalMs);
        }
    }

    return lastResult;
}
