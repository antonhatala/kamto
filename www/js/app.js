(() => {
	'use strict';

	document.addEventListener('click', (e) => {
		const opener = e.target.closest('[data-dialog-open]');
		if (opener) {
			document.getElementById(opener.dataset.dialogOpen)?.showModal();
			return;
		}
		if (e.target.closest('[data-dialog-close]')) {
			e.target.closest('dialog')?.close();
		}
	});

	for (const dialog of document.querySelectorAll('dialog[data-reopen]')) {
		dialog.showModal();
	}

	document.addEventListener('submit', (e) => {
		if (e.defaultPrevented) {
			return;
		}
		const form = e.target;
		if (form.dataset.submitting) {
			e.preventDefault();
			return;
		}
		form.dataset.submitting = '1';
		const buttons = form.querySelectorAll('button[type="submit"], input[type="submit"]');
		setTimeout(() => {
			for (const button of buttons) {
				button.disabled = true;
			}
		}, 0);
	});

	if ('serviceWorker' in navigator) {
		window.addEventListener('load', () => {
			navigator.serviceWorker.register('/sw.js').catch(() => {});
		});
	}

	function urlBase64ToUint8Array(base64String) {
		const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
		const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
		const rawData = atob(base64);
		const output = new Uint8Array(rawData.length);
		for (let i = 0; i < rawData.length; i++) {
			output[i] = rawData.charCodeAt(i);
		}
		return output;
	}

	function pushSupported() {
		return 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
	}

	function notStandalone() {
		return navigator.standalone !== true && !window.matchMedia('(display-mode: standalone)').matches;
	}

	function withTimeout(promise, ms) {
		return Promise.race([
			promise,
			new Promise((_, reject) => {
				setTimeout(() => reject(new Error('push-timeout')), ms);
			}),
		]);
	}

	function keysMismatch(currentKeyBuffer, expectedKeyBytes) {
		if (!currentKeyBuffer) {
			return false;
		}
		const current = new Uint8Array(currentKeyBuffer);
		if (current.length !== expectedKeyBytes.length) {
			return true;
		}
		for (let i = 0; i < current.length; i++) {
			if (current[i] !== expectedKeyBytes[i]) {
				return true;
			}
		}
		return false;
	}

	function initPushToggle() {
		const button = document.getElementById('push-toggle');
		const panel = document.getElementById('push-panel');
		if (!button || !panel) {
			return;
		}
		const statusEl = panel.querySelector('[data-push-status]');
		const hintEl = panel.querySelector('[data-push-hint]');
		const actionEl = panel.querySelector('[data-push-action]');
		const iconOffEl = button.querySelector('[data-push-icon-off]');
		const iconDotEl = button.querySelector('[data-push-icon-dot]');
		const publicKey = (button.dataset.vapidPublicKey || '').trim();

		let busy = false;

		function setHidden(el, isHidden) {
			el.toggleAttribute('hidden', isHidden);
		}

		function render(state) {
			setHidden(button, false);
			setHidden(iconOffEl, !(state === 'denied' || state === 'unsupported' || state === 'unconfigured'));
			setHidden(iconDotEl, state !== 'enabled');
			setHidden(hintEl, true);
			hintEl.textContent = '';
			setHidden(actionEl, true);
			actionEl.onclick = null;

			if (state === 'working') {
				button.setAttribute('aria-label', 'Notifikace: zpracovávám');
				statusEl.textContent = 'Chvilku strpení…';
				return;
			}
			if (state === 'enabled') {
				button.setAttribute('aria-label', 'Notifikace: zapnuté');
				statusEl.textContent = 'Notifikace jsou na tomto zařízení zapnuté.';
				actionEl.textContent = 'Vypnout notifikace';
				setHidden(actionEl, false);
				actionEl.onclick = disable;
				return;
			}
			if (state === 'disabled') {
				button.setAttribute('aria-label', 'Notifikace: vypnuté');
				statusEl.textContent = 'Zapněte si upomínku na den splatnosti přímo do zařízení.';
				actionEl.textContent = 'Zapnout notifikace';
				setHidden(actionEl, false);
				actionEl.onclick = enable;
				return;
			}
			if (state === 'denied') {
				button.setAttribute('aria-label', 'Notifikace: zamítnuté prohlížečem');
				statusEl.textContent = 'Notifikace jsou v prohlížeči zamítnuté.';
				hintEl.textContent = 'Povolte je v nastavení stránky prohlížeče a stránku načtěte znovu.';
				setHidden(hintEl, false);
				return;
			}
			if (state === 'unconfigured') {
				button.setAttribute('aria-label', 'Notifikace nejsou dostupné');
				statusEl.textContent = 'Server zatím nemá notifikace nastavené.';
				return;
			}
			if (state === 'error') {
				button.setAttribute('aria-label', 'Notifikace: chyba');
				statusEl.textContent = 'Notifikace se nepodařilo zapnout.';
				actionEl.textContent = 'Zkusit znovu';
				setHidden(actionEl, false);
				actionEl.onclick = enable;
				return;
			}
			if (state === 'unsupported') {
				button.setAttribute('aria-label', 'Notifikace nejsou podporované');
				statusEl.textContent = 'Tento prohlížeč push notifikace nepodporuje.';
				if (notStandalone()) {
					hintEl.textContent = 'Pokud jste na iPhonu nebo iPadu, přidejte Kamto na plochu (tlačítko Sdílet → Přidat na plochu) a notifikace zapněte odtud.';
					setHidden(hintEl, false);
				}
				return;
			}
		}

		async function currentSubscription() {
			const registration = await navigator.serviceWorker.getRegistration();
			return registration ? registration.pushManager.getSubscription() : null;
		}

		async function postSubscription(subscription) {
			const json = subscription.toJSON();
			const body = new URLSearchParams();
			body.set('endpoint', json.endpoint);
			body.set('p256dh', json.keys.p256dh);
			body.set('auth', json.keys.auth);
			return fetch('/push-subscription/?do=subscribe', {
				method: 'POST',
				body,
				signal: AbortSignal.timeout(10000),
			});
		}

		async function withBusy(action) {
			if (busy) {
				return;
			}
			busy = true;
			try {
				await action();
			} finally {
				busy = false;
			}
		}

		async function refreshImpl(confirmWithServer) {
			if (publicKey === '') {
				render('unconfigured');
				return;
			}
			if (!pushSupported()) {
				render('unsupported');
				return;
			}
			if (Notification.permission === 'denied') {
				render('denied');
				return;
			}
			try {
				let subscription = await currentSubscription();
				if (!subscription) {
					render('disabled');
					return;
				}
				if (!confirmWithServer) {
					render('enabled');
					return;
				}
				render('working');
				const expectedKey = urlBase64ToUint8Array(publicKey);
				if (keysMismatch(subscription.options && subscription.options.applicationServerKey, expectedKey)) {
					await subscription.unsubscribe().catch(() => {});
					const registration = await withTimeout(navigator.serviceWorker.ready, 10000);
					subscription = await registration.pushManager.subscribe({
						userVisibleOnly: true,
						applicationServerKey: expectedKey,
					});
				}
				const response = await postSubscription(subscription);
				render(response.status === 204 ? 'enabled' : 'disabled');
			} catch {
				render(confirmWithServer ? 'error' : 'disabled');
			}
		}

		async function enableImpl() {
			render('working');
			let createdSubscription = null;
			try {
				const permission = await Notification.requestPermission();
				if (permission !== 'granted') {
					render(permission === 'denied' ? 'denied' : 'disabled');
					return;
				}
				const registration = await withTimeout(navigator.serviceWorker.ready, 10000);
				let subscription = await withTimeout(registration.pushManager.getSubscription(), 10000);
				if (!subscription) {
					subscription = await registration.pushManager.subscribe({
						userVisibleOnly: true,
						applicationServerKey: urlBase64ToUint8Array(publicKey),
					});
					createdSubscription = subscription;
				}
				const response = await postSubscription(subscription);
				if (response.status !== 204) {
					throw new Error('subscribe-not-confirmed');
				}
				render('enabled');
			} catch {
				if (createdSubscription) {
					await createdSubscription.unsubscribe().catch(() => {});
				}
				render('error');
			}
		}

		async function disableImpl() {
			render('working');
			try {
				const subscription = await currentSubscription();
				if (subscription) {
					const endpoint = subscription.endpoint;
					await withTimeout(subscription.unsubscribe(), 10000);
					const body = new URLSearchParams();
					body.set('endpoint', endpoint);
					await fetch('/push-subscription/?do=unsubscribe', {
						method: 'POST',
						body,
						signal: AbortSignal.timeout(10000),
					}).catch(() => {});
				}
				render('disabled');
			} catch {
				render('error');
			}
		}

		function enable() {
			withBusy(enableImpl);
		}

		function disable() {
			withBusy(disableImpl);
		}

		panel.addEventListener('toggle', (event) => {
			if (event.newState === 'open') {
				withBusy(() => refreshImpl(true));
			}
		});

		withBusy(() => refreshImpl(false));
	}

	initPushToggle();
})();
