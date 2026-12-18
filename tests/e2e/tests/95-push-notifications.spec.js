// @ts-check
const crypto = require('crypto');
const path = require('path');
const { DatabaseSync } = require('node:sqlite');
const { test, expect } = require('@playwright/test');
const { login, hideTracyBar } = require('./helpers');
const { resetDb } = require('../reset-db');

test.use({ serviceWorkers: 'allow' });

function generateEcKeys() {
	const ecdh = crypto.createECDH('prime256v1');
	ecdh.generateKeys();
	return {
		p256dh: ecdh.getPublicKey().toString('base64url'),
		auth: crypto.randomBytes(16).toString('base64url'),
	};
}

function fakeEndpoint() {
	return `https://fcm.googleapis.com/fcm/send/e2e-${crypto.randomBytes(8).toString('hex')}`;
}

function readSubscriptionEndpoints() {
	const dbPath = path.resolve(__dirname, '../../../var/kamto.db');
	const db = new DatabaseSync(dbPath, { readOnly: true });
	try {
		return db.prepare('SELECT endpoint FROM push_subscription').all().map((row) => row.endpoint);
	} finally {
		db.close();
	}
}

function deleteSubscriptionByEndpoint(endpoint) {
	const dbPath = path.resolve(__dirname, '../../../var/kamto.db');
	const db = new DatabaseSync(dbPath);
	try {
		db.prepare('DELETE FROM push_subscription WHERE endpoint = ?').run(endpoint);
	} finally {
		db.close();
	}
}

async function setVapidPublicKey(page, key) {
	await page.addInitScript((value) => {
		const descriptor = Object.getOwnPropertyDescriptor(HTMLElement.prototype, 'dataset');
		const originalGet = descriptor.get;
		Object.defineProperty(HTMLElement.prototype, 'dataset', {
			configurable: true,
			get() {
				const realDataset = originalGet.call(this);
				if (this.id !== 'push-toggle') {
					return realDataset;
				}
				return new Proxy(realDataset, {
					get(target, prop) {
						return prop === 'vapidPublicKey' ? value : target[prop];
					},
				});
			},
		});
	}, key);
}

async function installFakePushManager(page, { endpoint, p256dh, auth, failSubscribeWith, startSubscribed, vapidKeyForSeed } = {}) {
	await page.addInitScript(([e, p, a, failWith, preSubscribed, seedKey]) => {
		const STORAGE_KEY = '__pushMockSubscribed';
		const KEY_STORAGE_KEY = '__pushMockSubscribedKey';
		window.__pushMockCalls = { subscribeCalls: 0, unsubscribeCalls: 0 };

		function urlBase64ToBytes(base64String) {
			const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
			const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
			const rawData = atob(base64);
			return Array.from(rawData, (char) => char.charCodeAt(0));
		}

		if (preSubscribed) {
			localStorage.setItem(STORAGE_KEY, '1');
			if (seedKey) {
				localStorage.setItem(KEY_STORAGE_KEY, JSON.stringify(urlBase64ToBytes(seedKey)));
			}
		}

		function isStoredAsSubscribed() {
			return localStorage.getItem(STORAGE_KEY) === '1';
		}

		function storedKeyBuffer() {
			const raw = localStorage.getItem(KEY_STORAGE_KEY);
			return raw ? new Uint8Array(JSON.parse(raw)).buffer : null;
		}

		function makeSubscription() {
			return {
				endpoint: e,
				options: { userVisibleOnly: true, applicationServerKey: storedKeyBuffer() },
				toJSON: () => ({ endpoint: e, keys: { p256dh: p, auth: a } }),
				unsubscribe: () => {
					window.__pushMockCalls.unsubscribeCalls += 1;
					localStorage.removeItem(STORAGE_KEY);
					localStorage.removeItem(KEY_STORAGE_KEY);
					return Promise.resolve(true);
				},
			};
		}

		window.PushManager.prototype.getSubscription = function () {
			return Promise.resolve(isStoredAsSubscribed() ? makeSubscription() : null);
		};
		window.PushManager.prototype.subscribe = function (options) {
			window.__pushMockCalls.subscribeCalls += 1;
			if (failWith) {
				return Promise.reject(new Error(failWith));
			}
			localStorage.setItem(STORAGE_KEY, '1');
			if (options && options.applicationServerKey) {
				localStorage.setItem(KEY_STORAGE_KEY, JSON.stringify(Array.from(new Uint8Array(options.applicationServerKey))));
			}
			return Promise.resolve(makeSubscription());
		};
	}, [endpoint ?? null, p256dh ?? null, auth ?? null, failSubscribeWith ?? null, startSubscribed ?? false, vapidKeyForSeed ?? null]);
}

async function hasLingeringMockSubscription(page) {
	return page.evaluate(() => localStorage.getItem('__pushMockSubscribed') === '1');
}

async function setNotificationPermission(context, page, setting) {
	const client = await context.newCDPSession(page);
	const origin = new URL(page.url()).origin;
	const { targetInfo } = await client.send('Target.getTargetInfo');
	await client.send('Browser.setPermission', {
		permission: { name: 'notifications' },
		setting,
		origin,
		browserContextId: targetInfo.browserContextId,
	});
}

async function waitForServiceWorkerReady(page, timeoutMs = 10_000) {
	return page.evaluate((timeout) => Promise.race([
		navigator.serviceWorker.ready.then(() => true),
		new Promise((resolve) => setTimeout(() => resolve(false), timeout)),
	]), timeoutMs);
}

function bell(page) {
	return page.getByRole('button', { name: /^Notifikace/ });
}

function panel(page) {
	return page.getByRole('dialog', { name: 'Notifikace' });
}

function bellOffIcon(page) {
	return bell(page).locator('[data-push-icon-off]');
}

function bellDotIcon(page) {
	return bell(page).locator('[data-push-icon-dot]');
}

test.describe('Push notifications — no JavaScript', () => {
	test.use({ javaScriptEnabled: false });
	test.beforeEach(() => resetDb());

	test('without JavaScript the bell is never revealed (feature is JS-only by design)', async ({ page }) => {
		await login(page);

		await expect(page.getByRole('button', { name: /^Notifikace/ })).toHaveCount(0);
	});
});

test.describe('Push notifications — unconfigured (dev default, no VAPID keys on the server)', () => {
	test.beforeEach(() => resetDb());

	test('shows a clear "unconfigured" state and offers no action button', async ({ page }) => {
		await setVapidPublicKey(page, '');
		await login(page);

		await bell(page).click();
		await expect(panel(page)).toBeVisible();
		await expect(panel(page).getByText('Server zatím nemá notifikace nastavené.')).toBeVisible();
		await expect(bell(page)).toHaveAttribute('aria-label', 'Notifikace nejsou dostupné');

		await expect(panel(page).getByRole('button', { name: 'Zapnout notifikace' })).toHaveCount(0);
		await expect(panel(page).getByRole('button', { name: 'Vypnout notifikace' })).toHaveCount(0);
		await expect(panel(page).getByRole('button', { name: 'Zkusit znovu' })).toHaveCount(0);
		await expect(panel(page).getByRole('button')).toHaveCount(1);
	});
});

test.describe('Push notifications — permission denied', () => {
	test.beforeEach(() => resetDb());

	test('shows the denied state, with a hint, and offers no action that could not succeed', async ({ page, context }) => {
		await setVapidPublicKey(page, generateEcKeys().p256dh);
		await login(page);
		await setNotificationPermission(context, page, 'denied');
		await page.reload();

		await bell(page).click();
		await expect(panel(page).getByText('Notifikace jsou v prohlížeči zamítnuté.')).toBeVisible();
		await expect(panel(page).getByText('Povolte je v nastavení stránky prohlížeče a stránku načtěte znovu.')).toBeVisible();
		await expect(bell(page)).toHaveAttribute('aria-label', 'Notifikace: zamítnuté prohlížečem');

		await expect(panel(page).getByRole('button')).toHaveCount(1);
		await expect(bellOffIcon(page)).toBeVisible();
		await expect(bellDotIcon(page)).toBeHidden();
	});
});

test.describe('Push notifications — enable / disable (mocked PushManager, real server round-trip)', () => {
	test.beforeEach(() => resetDb());

	test('enabling performs a real subscribe POST that is persisted server-side; disabling removes it', async ({ page, context }) => {
		const vapidKey = generateEcKeys().p256dh;
		const { p256dh, auth } = generateEcKeys();
		const endpoint = fakeEndpoint();

		await setVapidPublicKey(page, vapidKey);
		await installFakePushManager(page, { endpoint, p256dh, auth });
		await context.grantPermissions(['notifications']);

		await login(page);

		await bell(page).click();
		await expect(panel(page).getByText('Zapněte si upomínku na den splatnosti přímo do zařízení.')).toBeVisible();

		const subscribeResponsePromise = page.waitForResponse((response) => response.url().includes('/push-subscription/') && response.url().includes('do=subscribe'));
		await panel(page).getByRole('button', { name: 'Zapnout notifikace' }).click();
		const subscribeResponse = await subscribeResponsePromise;
		expect(subscribeResponse.status()).toBe(204);

		await expect(panel(page).getByText('Notifikace jsou na tomto zařízení zapnuté.')).toBeVisible();
		await expect(bell(page)).toHaveAttribute('aria-label', 'Notifikace: zapnuté');
		await expect(panel(page).getByRole('button', { name: 'Vypnout notifikace' })).toBeVisible();
		await expect(bellDotIcon(page)).toBeVisible();
		await expect(bellOffIcon(page)).toBeHidden();

		expect(readSubscriptionEndpoints()).toContain(endpoint);

		const unsubscribeResponsePromise = page.waitForResponse((response) => response.url().includes('/push-subscription/') && response.url().includes('do=unsubscribe'));
		await panel(page).getByRole('button', { name: 'Vypnout notifikace' }).click();
		const unsubscribeResponse = await unsubscribeResponsePromise;
		expect(unsubscribeResponse.status()).toBe(204);

		await expect(panel(page).getByText('Zapněte si upomínku na den splatnosti přímo do zařízení.')).toBeVisible();
		await expect(bell(page)).toHaveAttribute('aria-label', 'Notifikace: vypnuté');

		expect(readSubscriptionEndpoints()).not.toContain(endpoint);
	});
});

test.describe('Push notifications — success contract (status === 204, never response.ok)', () => {
	test.beforeEach(() => resetDb());

	test('SECURITY: a 200 OK HTML response (as if silently redirected) is NOT treated as success, and the browser-side subscription is rolled back', async ({ page, context }) => {
		const vapidKey = generateEcKeys().p256dh;
		const { p256dh, auth } = generateEcKeys();
		const endpoint = fakeEndpoint();

		await setVapidPublicKey(page, vapidKey);
		await installFakePushManager(page, { endpoint, p256dh, auth });
		await context.grantPermissions(['notifications']);

		await login(page);

		await page.route('**/push-subscription/**', (route) => route.fulfill({
			status: 200,
			contentType: 'text/html; charset=utf-8',
			body: '<!DOCTYPE html><html><body>Přihlášení</body></html>',
		}));

		await bell(page).click();
		await panel(page).getByRole('button', { name: 'Zapnout notifikace' }).click();

		await expect(panel(page).getByText('Notifikace se nepodařilo zapnout.')).toBeVisible();
		await expect(bell(page)).toHaveAttribute('aria-label', 'Notifikace: chyba');
		await expect(panel(page).getByRole('button', { name: 'Zkusit znovu' })).toBeVisible();
		await expect(panel(page).getByRole('button', { name: 'Vypnout notifikace' })).toHaveCount(0);
		await expect(panel(page).getByText('Notifikace jsou na tomto zařízení zapnuté.')).toHaveCount(0);

		const calls = await page.evaluate(() => window.__pushMockCalls);
		expect(calls.unsubscribeCalls).toBe(1);
		expect(await hasLingeringMockSubscription(page)).toBe(false);

		expect(readSubscriptionEndpoints()).not.toContain(endpoint);
	});

	test('a real 400 from the server (endpoint outside the allowlist) also rolls back the browser-side subscription', async ({ page, context }) => {
		const vapidKey = generateEcKeys().p256dh;
		const endpoint = 'https://evil.example.com/not-on-the-allowlist';

		await setVapidPublicKey(page, vapidKey);
		await installFakePushManager(page, { endpoint, p256dh: 'invalid', auth: 'invalid' });
		await context.grantPermissions(['notifications']);

		await login(page);

		const subscribeResponsePromise = page.waitForResponse((response) => response.url().includes('/push-subscription/') && response.url().includes('do=subscribe'));
		await bell(page).click();
		await panel(page).getByRole('button', { name: 'Zapnout notifikace' }).click();
		const subscribeResponse = await subscribeResponsePromise;
		expect(subscribeResponse.status()).toBe(400);

		await expect(panel(page).getByText('Notifikace se nepodařilo zapnout.')).toBeVisible();

		const calls = await page.evaluate(() => window.__pushMockCalls);
		expect(calls.unsubscribeCalls).toBe(1);
		expect(await hasLingeringMockSubscription(page)).toBe(false);

		expect(readSubscriptionEndpoints()).not.toContain(endpoint);
	});

	test('a hard network failure on the subscribe POST does not leave a lingering browser-side subscription, even after a reload', async ({ page, context }) => {
		const vapidKey = generateEcKeys().p256dh;
		const { p256dh, auth } = generateEcKeys();
		const endpoint = fakeEndpoint();

		await setVapidPublicKey(page, vapidKey);
		await installFakePushManager(page, { endpoint, p256dh, auth });
		await context.grantPermissions(['notifications']);

		await login(page);

		await page.route('**/push-subscription/**', (route) => route.abort('connectionrefused'));

		await bell(page).click();
		await panel(page).getByRole('button', { name: 'Zapnout notifikace' }).click();

		await expect(panel(page).getByText('Notifikace se nepodařilo zapnout.')).toBeVisible();

		await page.unroute('**/push-subscription/**');
		await page.reload();

		await bell(page).click();
		await expect(panel(page).getByText('Zapněte si upomínku na den splatnosti přímo do zařízení.')).toBeVisible();
		await expect(bell(page)).toHaveAttribute('aria-label', 'Notifikace: vypnuté');
		await expect(panel(page).getByRole('button', { name: 'Vypnout notifikace' })).toHaveCount(0);

		expect(readSubscriptionEndpoints()).not.toContain(endpoint);
	});
});

test.describe('Push notifications — opening the panel reconciles the browser subscription with the server', () => {
	test.beforeEach(() => resetDb());

	test('a subscription the browser has but the server never persisted is silently re-submitted and adopted on open', async ({ page, context }) => {
		const vapidKey = generateEcKeys().p256dh;
		const { p256dh, auth } = generateEcKeys();
		const endpoint = fakeEndpoint();

		await setVapidPublicKey(page, vapidKey);
		await installFakePushManager(page, { endpoint, p256dh, auth, startSubscribed: true, vapidKeyForSeed: vapidKey });
		await context.grantPermissions(['notifications']);

		await login(page);

		expect(readSubscriptionEndpoints()).not.toContain(endpoint);

		const reconcileResponsePromise = page.waitForResponse((response) => response.url().includes('/push-subscription/') && response.url().includes('do=subscribe'));
		await bell(page).click();
		const reconcileResponse = await reconcileResponsePromise;
		expect(reconcileResponse.status()).toBe(204);

		await expect(panel(page).getByText('Notifikace jsou na tomto zařízení zapnuté.')).toBeVisible();
		await expect(bell(page)).toHaveAttribute('aria-label', 'Notifikace: zapnuté');

		expect(readSubscriptionEndpoints()).toContain(endpoint);
	});

	test('if the server has since lost the row (e.g. restored from an older backup), reopening the panel re-saves it without flashing an intermediate state', async ({ page, context }) => {
		const vapidKey = generateEcKeys().p256dh;
		const { p256dh, auth } = generateEcKeys();
		const endpoint = fakeEndpoint();

		await setVapidPublicKey(page, vapidKey);
		await installFakePushManager(page, { endpoint, p256dh, auth });
		await context.grantPermissions(['notifications']);

		await login(page);

		await bell(page).click();
		const firstSubscribeResponsePromise = page.waitForResponse((response) => response.url().includes('/push-subscription/') && response.url().includes('do=subscribe'));
		await panel(page).getByRole('button', { name: 'Zapnout notifikace' }).click();
		await firstSubscribeResponsePromise;
		await expect(panel(page).getByText('Notifikace jsou na tomto zařízení zapnuté.')).toBeVisible();
		expect(readSubscriptionEndpoints()).toContain(endpoint);

		deleteSubscriptionByEndpoint(endpoint);
		expect(readSubscriptionEndpoints()).not.toContain(endpoint);

		await page.keyboard.press('Escape');
		await expect(panel(page)).toBeHidden();

		await page.evaluate(() => {
			const status = document.querySelector('[data-push-status]');
			window.pushStatusTexts = [];
			new MutationObserver(() => window.pushStatusTexts.push(status.textContent)).observe(status, { childList: true, characterData: true, subtree: true });
		});
		const reconcileResponsePromise = page.waitForResponse((response) => response.url().includes('/push-subscription/') && response.url().includes('do=subscribe'));
		await bell(page).click();
		const reconcileResponse = await reconcileResponsePromise;
		expect(reconcileResponse.status()).toBe(204);

		await expect(panel(page).getByText('Notifikace jsou na tomto zařízení zapnuté.')).toBeVisible();
		expect(readSubscriptionEndpoints()).toContain(endpoint);
		const texts = await page.evaluate(() => window.pushStatusTexts);
		expect(texts.every((text) => text === 'Notifikace jsou na tomto zařízení zapnuté.'), texts.join(' | ')).toBe(true);
	});

	test('SECURITY: if that reconciliation is rejected by the server, the panel does not lie that notifications are enabled', async ({ page, context }) => {
		const vapidKey = generateEcKeys().p256dh;
		const { p256dh, auth } = generateEcKeys();
		const endpoint = fakeEndpoint();

		await setVapidPublicKey(page, vapidKey);
		await installFakePushManager(page, { endpoint, p256dh, auth, startSubscribed: true, vapidKeyForSeed: vapidKey });
		await context.grantPermissions(['notifications']);

		await login(page);

		await page.route('**/push-subscription/**', (route) => route.fulfill({ status: 500, body: '' }));

		await bell(page).click();
		await expect(panel(page).getByText('Zapněte si upomínku na den splatnosti přímo do zařízení.')).toBeVisible();
		await expect(bell(page)).toHaveAttribute('aria-label', 'Notifikace: vypnuté');
		await expect(panel(page).getByText('Notifikace jsou na tomto zařízení zapnuté.')).toHaveCount(0);

		expect(readSubscriptionEndpoints()).not.toContain(endpoint);
	});
});

test.describe('Push notifications — a dismissed permission prompt is not reported as denied', () => {
	test.beforeEach(() => resetDb());

	test('closing the browser permission prompt without deciding leaves the toggle retryable ("disabled"), not "denied"', async ({ page }) => {
		await setVapidPublicKey(page, generateEcKeys().p256dh);
		await page.addInitScript(() => {
			Notification.requestPermission = () => Promise.resolve('default');
		});

		await login(page);

		await bell(page).click();
		await panel(page).getByRole('button', { name: 'Zapnout notifikace' }).click();

		await expect(panel(page).getByText('Zapněte si upomínku na den splatnosti přímo do zařízení.')).toBeVisible();
		await expect(bell(page)).toHaveAttribute('aria-label', 'Notifikace: vypnuté');
		await expect(panel(page).getByRole('button', { name: 'Zapnout notifikace' })).toBeVisible();
		await expect(panel(page).getByText('Notifikace jsou v prohlížeči zamítnuté.')).toHaveCount(0);
	});
});

test.describe('Push notifications — unsupported hint no longer depends on the user agent', () => {
	test.use({ userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36' });
	test.beforeEach(() => resetDb());

	test('a non-iOS browser without PushManager, outside of standalone mode, still gets the "add to home screen" hint', async ({ page }) => {
		await setVapidPublicKey(page, generateEcKeys().p256dh);
		await page.addInitScript(() => {
			delete window.PushManager;
		});

		await login(page);

		await bell(page).click();
		await expect(panel(page).getByText('Tento prohlížeč push notifikace nepodporuje.')).toBeVisible();
		await expect(panel(page).getByText(/přidejte Kamto na plochu/)).toBeVisible();
	});
});

test.describe('Push notifications — service worker must not intercept the subscribe POST', () => {
	test.beforeEach(() => resetDb());

	test('the POST to /push-subscription/?do=subscribe is answered by the network directly, never by the service worker fetch handler', async ({ page, context }) => {
		await login(page);
		const becameReady = await waitForServiceWorkerReady(page);
		expect(becameReady).toBe(true);

		const cdp = await context.newCDPSession(page);
		await cdp.send('Network.enable');
		const fromServiceWorkerPromise = new Promise((resolve) => {
			cdp.on('Network.responseReceived', (event) => {
				if (event.response.url.includes('/push-subscription/') && event.response.url.includes('do=subscribe')) {
					resolve(Boolean(event.response.fromServiceWorker));
				}
			});
		});

		await page.evaluate(() => fetch('/push-subscription/?do=subscribe', {
			method: 'POST',
			body: new URLSearchParams({ endpoint: 'https://fcm.googleapis.com/fcm/send/probe', p256dh: 'x', auth: 'y' }),
		}));

		const fromServiceWorker = await fromServiceWorkerPromise;
		expect(fromServiceWorker).toBe(false);
	});
});

test.describe('Push notifications — keyboard & accessibility', () => {
	test.beforeEach(() => resetDb());

	test('the panel opens with Enter on the focused bell and closes with Escape', async ({ page }) => {
		await login(page);

		await bell(page).focus();
		await page.keyboard.press('Enter');
		await expect(panel(page)).toBeVisible();

		await page.keyboard.press('Escape');
		await expect(panel(page)).toBeHidden();
	});

	test('the close (X) button closes the panel and receives a visible focus ring', async ({ page }) => {
		await login(page);

		await bell(page).click();
		await expect(panel(page)).toBeVisible();

		const closeButton = panel(page).getByRole('button', { name: 'Zavřít' });
		await page.keyboard.press('Tab');
		await expect(closeButton).toBeFocused();
		const boxShadow = await closeButton.evaluate((el) => getComputedStyle(el).boxShadow);
		expect(boxShadow).not.toBe('none');

		await closeButton.click();
		await expect(panel(page)).toBeHidden();
	});

	test('the bell carries a descriptive aria-label reflecting the current state', async ({ page }) => {
		await login(page);

		await expect(bell(page)).toHaveAttribute('aria-label', /^Notifikace/);
	});
});

test.describe('Push notifications — mobile viewport (390px)', () => {
	test.use({ viewport: { width: 390, height: 844 } });
	test.beforeEach(() => resetDb());

	test('the bell is hidden and the panel opened via Účet fits within a 390px-wide viewport without overflow', async ({ page }) => {
		await hideTracyBar(page);
		await login(page);

		await expect(bell(page)).toBeHidden();

		await page.getByRole('navigation', { name: 'Hlavní navigace' }).getByRole('button', { name: 'Účet' }).click();
		await expect(panel(page)).toBeVisible();
		const panelBox = await panel(page).boundingBox();
		expect(panelBox).not.toBeNull();
		expect(panelBox.x).toBeGreaterThanOrEqual(0);
		expect(panelBox.x + panelBox.width).toBeLessThanOrEqual(390);

		const hasHorizontalScroll = await page.evaluate(() => [document.documentElement, document.querySelector('.app-scroll')]
			.some((el) => el.scrollWidth > el.clientWidth));
		expect(hasHorizontalScroll).toBe(false);
	});
});

test.describe('Security — no inline <script> on the authenticated dashboard (CSP script-src \'self\')', () => {
	test.beforeEach(() => resetDb());

	test('SECURITY: the dashboard (with the bell) never inlines an application <script> tag (Tracy\'s dev-only debug bar aside)', async ({ page }) => {
		await login(page);

		const inlineScripts = await page.locator('script:not([src])').allTextContents();
		const nonTracyInlineScripts = inlineScripts.filter((content) => !content.includes('Tracy'));

		expect(nonTracyInlineScripts).toEqual([]);
	});
});
