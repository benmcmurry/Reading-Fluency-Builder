(() => {
    'use strict';

    const node = document.getElementById('fbv2-lti-config');
    const status = document.getElementById('status');
    if (!node || !status) return;
    let config;
    try {
        config = JSON.parse(node.textContent || '{}');
    } catch {
        status.textContent = 'Canvas connection data is invalid. Reopen the assignment from Canvas.';
        return;
    }

    function platformFrame() {
        const container = window.parent !== window ? window.parent : window.opener;
        if (!container) throw new Error('Canvas window is unavailable.');
        if (config.target === '_parent') return container;
        const frame = container.frames[config.target];
        if (!frame) throw new Error('Canvas storage frame is unavailable.');
        return frame;
    }

    function messageId() {
        if (crypto.randomUUID) return crypto.randomUUID();
        const bytes = new Uint8Array(16);
        crypto.getRandomValues(bytes);
        return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
    }

    function request(subject, key, value) {
        return new Promise((resolve, reject) => {
            const target = platformFrame();
            const id = messageId();
            const expectedSubject = `${subject}.response`;
            const timer = setTimeout(() => {
                window.removeEventListener('message', receive);
                reject(new Error('Canvas storage did not respond.'));
            }, 4000);
            function receive(event) {
                const data = event.data;
                if (event.origin !== config.origin || event.source !== target || !data || typeof data !== 'object'
                    || data.subject !== expectedSubject || data.message_id !== id || data.key !== key) return;
                clearTimeout(timer);
                window.removeEventListener('message', receive);
                if (data.error) {
                    reject(new Error('Canvas storage rejected this launch.'));
                } else {
                    resolve(data.value);
                }
            }
            window.addEventListener('message', receive);
            const message = { subject, message_id: id, key };
            if (subject === 'lti.put_data') message.value = value;
            target.postMessage(message, config.origin);
        });
    }

    async function run() {
        if (config.mode === 'put') {
            try {
                const stored = await request('lti.put_data', config.key, config.value);
                if (stored !== config.value) throw new Error('Canvas storage confirmation did not match.');
            } catch {
                // The secure HttpOnly cookie set by login.php is the fallback.
            }
            window.location.replace(config.authorizationUrl);
            return;
        }
        if (config.mode !== 'get') throw new Error('Canvas connection mode is invalid.');
        const proof = await request('lti.get_data', config.key);
        if (typeof proof !== 'string' || proof === '') throw new Error('Canvas browser storage did not contain this launch. Reopen it from Canvas.');
        const body = new URLSearchParams({
            verify_platform: '1', state: config.state, id_token: config.idToken,
            binding_proof: proof,
        });
        const response = await fetch(config.verifyUrl, {
            method: 'POST', credentials: 'include',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
            body,
        });
        const result = await response.json();
        if (!response.ok || !result.redirect) throw new Error(result.error || 'Canvas launch could not be verified.');
        const redirect = new URL(result.redirect, window.location.href);
        const appPath = new URL(config.verifyUrl).pathname.replace(/lti\/launch\.php$/, '');
        if (redirect.origin !== window.location.origin || !redirect.pathname.startsWith(appPath)) throw new Error('Canvas returned an unsafe destination.');
        request('lti.put_data', config.key, null).catch(() => {});
        window.location.replace(redirect.href);
    }

    run().catch((error) => {
        status.textContent = error.message || 'Canvas connection failed. Reopen it from Canvas.';
    });
})();
