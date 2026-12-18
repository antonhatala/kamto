const CACHE_VERSION = 'kamto-static-v13';

const CORE_ASSETS = ['/css/app.css', '/js/app.js', '/manifest.json', '/offline.html'];

const ICON_ASSETS = [
	'/icons/icon.svg',
	'/icons/icon-maskable.svg',
	'/icons/favicon.png',
	'/icons/icon-192.png',
	'/icons/icon-192-maskable.png',
	'/icons/icon-512.png',
	'/icons/icon-512-maskable.png',
	'/icons/apple-touch-icon.png',
];

function freshRequest(url) {
	return new Request(url, { cache: 'reload' });
}

self.addEventListener('install', (event) => {
	event.waitUntil((async () => {
		const cache = await caches.open(CACHE_VERSION);
		await cache.addAll(CORE_ASSETS.map(freshRequest));
		await Promise.allSettled(ICON_ASSETS.map((url) => cache.add(freshRequest(url))));
		await self.skipWaiting();
	})());
});

self.addEventListener('activate', (event) => {
	event.waitUntil((async () => {
		const keys = await caches.keys();
		await Promise.all(keys.filter((key) => key !== CACHE_VERSION).map((key) => caches.delete(key)));
		await self.clients.claim();
	})());
});

self.addEventListener('fetch', (event) => {
	const request = event.request;
	const url = new URL(request.url);

	if (request.method !== 'GET' || url.origin !== self.location.origin || url.search) {
		return;
	}

	if (request.mode === 'navigate') {
		event.respondWith(fetch(request).catch(() => caches.match('/offline.html')));
		return;
	}

	if (
		url.pathname.startsWith('/css/')
		|| url.pathname.startsWith('/js/')
		|| url.pathname.startsWith('/icons/')
		|| url.pathname === '/manifest.json'
	) {
		event.respondWith((async () => {
			const cached = await caches.match(request);
			if (cached) {
				return cached;
			}
			const response = await fetch(request);
			if (response.ok) {
				const cache = await caches.open(CACHE_VERSION);
				cache.put(request, response.clone());
			}
			return response;
		})());
	}
});

self.addEventListener('push', (event) => {
	let title = 'Kamto';
	let body = 'Máte novou upomínku na platbu.';

	if (event.data) {
		try {
			const payload = event.data.json();
			if (typeof payload.title === 'string') {
				title = payload.title;
			}
			if (typeof payload.body === 'string') {
				body = payload.body;
			}
		} catch {
		}
	}

	event.waitUntil(
		self.registration.showNotification(title, {
			body,
			icon: '/icons/icon-192.png',
			badge: '/icons/icon-192.png',
		}),
	);
});

self.addEventListener('notificationclick', (event) => {
	event.notification.close();

	event.waitUntil((async () => {
		const [client] = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });

		if (client) {
			return client.focus().catch(() => {});
		}

		return self.clients.openWindow('/');
	})());
});

self.addEventListener('pushsubscriptionchange', (event) => {
	event.waitUntil((async () => {
		if (!event.oldSubscription) {
			return;
		}

		const oldEndpoint = event.oldSubscription.endpoint;
		const subscription = event.newSubscription
			?? await self.registration.pushManager.subscribe(event.oldSubscription.options);
		const json = subscription.toJSON();

		const subscribeBody = new URLSearchParams();
		subscribeBody.set('endpoint', json.endpoint);
		subscribeBody.set('p256dh', json.keys.p256dh);
		subscribeBody.set('auth', json.keys.auth);
		const response = await fetch('/push-subscription/?do=subscribe', { method: 'POST', body: subscribeBody });

		if (response.status !== 204 || oldEndpoint === json.endpoint) {
			return;
		}

		const unsubscribeBody = new URLSearchParams();
		unsubscribeBody.set('endpoint', oldEndpoint);
		await fetch('/push-subscription/?do=unsubscribe', { method: 'POST', body: unsubscribeBody }).catch(() => {});
	})());
});
