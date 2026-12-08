(() => {
    'use strict';

    const form = document.querySelector('[data-ta-connection]');
    if (!form) return;

    const button = form.querySelector('[data-ta-authorize]');
    const status = form.querySelector('[data-ta-connection-status]');
    const manual = document.querySelector('[data-ta-connection-manual]');
    const url = new URL(button.dataset.url);
    url.searchParams.set('origin', window.location.origin);
    url.searchParams.set('challenge', button.dataset.challenge);

    let popup;
    let approved = false;
    let completing = false;

    async function complete() {
        if (completing) return;
        completing = true;
        button.disabled = true;
        status.textContent = 'Connexion à InfraCheck en cours…';

        try {
            // The WordPress field named action masks the form property.
            const adminPost = new URL(form.getAttribute('action'), document.baseURI);
            const response = await fetch(adminPost.pathname + adminPost.search, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                body: new URLSearchParams(new FormData(form)),
            });
            if (response.status === 403 || response.redirected) {
                throw new Error('Rechargez la configuration WordPress pour renouveler la session.');
            }
            const result = await response.json();
            if (!response.ok || result.connected !== true) {
                throw new Error(result.notice || 'La connexion a échoué.');
            }

            if (popup && !popup.closed) {
                popup.postMessage({ type: 'infracheck-connected', hash: button.dataset.hash }, url.origin);
            }
            const destination = new URL(window.location.href);
            destination.searchParams.set('ta_notice', 'connected');
            window.location.replace(destination.href);
        } catch (error) {
            status.textContent = error instanceof TypeError || error instanceof SyntaxError
                ? 'WordPress n’a pas pu terminer la connexion. Réessayez.'
                : error.message;
            manual.open = true;
            button.textContent = 'Réessayer la connexion';
            button.disabled = false;
            completing = false;
        }
    }

    window.addEventListener('message', (event) => {
        if (event.origin !== url.origin || event.source !== popup || event.data?.hash !== button.dataset.hash) return;

        if (event.data.type === 'infracheck-ready') {
            popup.postMessage({
                type: 'infracheck-proof',
                hash: button.dataset.hash,
                proof: button.dataset.proof,
            }, url.origin);
        } else if (event.data.type === 'infracheck-approved') {
            approved = true;
            complete();
        }
    });

    button.addEventListener('click', () => {
        if (approved) {
            complete();
            return;
        }
        if (popup && !popup.closed) {
            popup.focus();
            return;
        }
        popup = window.open(url.href, '_blank');
        if (!popup || popup.closed) {
            status.textContent = 'Le navigateur a bloqué l’ouverture. Autorisez-la ou utilisez l’autre méthode.';
            manual.open = true;
            return;
        }
        status.textContent = 'Confirmez l’autorisation dans l’onglet TechAtelier.';
    });

    form.hidden = false;
})();
