function getXsrfToken() {
    const match = document.cookie.match(new RegExp('(^|;\\s*)XSRF-TOKEN=([^;]*)'));
    return match ? decodeURIComponent(match[2]) : '';
}

export async function csrfFetch(url, options = {}) {
    const isFormData = typeof FormData !== 'undefined' && options.body instanceof FormData;

    const headers = {
        ...(isFormData ? {} : { 'Content-Type': 'application/json' }),
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-XSRF-TOKEN': getXsrfToken(),
        ...(options.headers || {}),
    };

    if (isFormData) {
        delete headers['Content-Type'];
        delete headers['content-type'];
    }

    const metaToken = typeof document !== 'undefined'
        ? document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
        : null;

    if (metaToken && !headers['X-CSRF-TOKEN']) {
        headers['X-CSRF-TOKEN'] = metaToken;
    }

    const res = await fetch(url, {
        ...options,
        headers,
        credentials: 'same-origin',
    });

    if (res.status === 401) {
        const data = await res.clone().json().catch(() => null);
        if (data?.session_replaced === true && typeof window !== 'undefined') {
            window.location.href = data.redirect || '/login?reason=session_replaced';
        }
    }

    return res;
}
