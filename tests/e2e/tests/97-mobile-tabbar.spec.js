const { test, expect } = require('@playwright/test');
const { login, hideTracyBar } = require('./helpers');
const { resetDb } = require('../reset-db');

const MOBILE = { width: 393, height: 852 };
const STANDALONE = ':root { --top-inset: 3rem !important; --page-top: 0.25rem !important; }';

function mainNav(page) {
	return page.getByRole('navigation', { name: 'Hlavní navigace' });
}

async function addMonthlyService(page, { name, amount, dueDay }) {
	await page.goto('/service/add');
	await page.getByLabel('Název').fill(name);
	await page.getByLabel('Částka (Kč)').fill(amount);
	await page.getByLabel('Den splatnosti').fill(String(dueDay));
	await page.getByRole('button', { name: 'Uložit' }).click();
	await expect(page).toHaveURL(/\/service\/(\?.*)?$/);
}

test.describe('Mobile tab bar', () => {
	test.use({ viewport: MOBILE });

	test.beforeEach(async ({ page }) => {
		await hideTracyBar(page);
		await login(page);
	});

	test('mobile shows bottom tab bar instead of the header', async ({ page }) => {
		await expect(page.getByRole('banner')).toBeHidden();

		const nav = mainNav(page);
		for (const name of ['Co zaplatit', 'Přehledy', 'Služby', 'Kategorie']) {
			await expect(nav.getByRole('link', { name })).toBeVisible();
		}
		await expect(nav.getByRole('button', { name: 'Účet' })).toBeVisible();
		await expect(nav.getByRole('link', { name: 'Co zaplatit' })).toHaveAttribute('aria-current', 'page');
	});

	test('tab bar navigates and marks the current section', async ({ page }) => {
		const nav = mainNav(page);
		await nav.getByRole('link', { name: 'Přehledy' }).click();

		await expect(page).toHaveURL(/\/overview\//);
		await expect(nav.getByRole('link', { name: 'Přehledy' })).toHaveAttribute('aria-current', 'page');
		await expect(nav.getByRole('link', { name: 'Co zaplatit' })).not.toHaveAttribute('aria-current', 'page');
	});

	test('account panel logs out on mobile', async ({ page }) => {
		await mainNav(page).getByRole('button', { name: 'Účet' }).click();

		const panel = page.getByRole('dialog', { name: 'Notifikace' });
		await expect(panel).toBeVisible();
		await panel.getByRole('button', { name: 'Odhlásit se' }).click();

		await expect(page).toHaveURL(/\/sign\/in/);
	});

	test('tab bar fits a 320px wide screen', async ({ page }) => {
		await page.setViewportSize({ width: 320, height: 568 });
		await page.goto('/');

		const box = await page.locator('.tabbar').boundingBox();
		expect(box).not.toBeNull();
		expect(box.x).toBeGreaterThanOrEqual(0);
		expect(box.x + box.width).toBeLessThanOrEqual(320);
		await expect(mainNav(page).getByRole('button', { name: 'Účet' })).toBeVisible();
	});

	test('last item of a long page scrolls above the tab bar', async ({ page }) => {
		resetDb();
		for (let i = 1; i <= 10; i++) {
			await addMonthlyService(page, { name: `Služba ${String(i).padStart(2, '0')}`, amount: '100', dueDay: 10 });
		}

		await page.goto('/service/');
		const last = page.getByRole('main').getByRole('listitem').last();
		await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));

		const itemBox = await last.boundingBox();
		const barBox = await page.locator('.tabbar').boundingBox();
		expect(itemBox).not.toBeNull();
		expect(barBox).not.toBeNull();
		expect(itemBox.y + itemBox.height).toBeLessThan(barBox.y);
	});

	test('keyboard focus never ends up under the tab bar on a long page', async ({ page }) => {
		resetDb();
		for (let i = 1; i <= 10; i++) {
			await addMonthlyService(page, { name: `Služba ${String(i).padStart(2, '0')}`, amount: '100', dueDay: 10 });
		}

		await page.goto('/service/');
		const barTop = (await page.locator('.tabbar').boundingBox()).y;

		for (let i = 0; i < 25; i++) {
			await page.keyboard.press('Tab');
			const result = await page.evaluate(() => {
				const el = document.activeElement;
				return {
					inMain: !!el.closest('main'),
					inNav: !!el.closest('nav[aria-label="Hlavní navigace"]'),
					bottom: el.getBoundingClientRect().bottom,
				};
			});
			if (result.inMain && !result.inNav) {
				expect(result.bottom).toBeLessThan(barTop);
			}
		}
	});

	test('sticky toolbar does not repaint over the flash message when the top inset is applied', async ({ page }) => {
		resetDb();
		const today = new Date().getDate();
		await addMonthlyService(page, { name: 'Netflix', amount: '199', dueDay: today });
		for (let i = 1; i <= 8; i++) {
			await addMonthlyService(page, { name: `Služba ${i}`, amount: '100', dueDay: today });
		}

		await page.goto('/');
		await page.getByRole('button', { name: 'Označit Netflix jako zaplacené' }).click();
		const status = page.getByRole('status');
		await expect(status).toHaveText('Platba byla označena jako zaplacená.');
		await page.addStyleTag({ content: STANDALONE });

		const toolbar = page.locator('.page-toolbar');
		const statusBox = await status.boundingBox();
		const toolbarBox = await toolbar.boundingBox();
		expect(statusBox).not.toBeNull();
		expect(toolbarBox).not.toBeNull();
		expect(statusBox.y + statusBox.height).toBeLessThanOrEqual(toolbarBox.y);

		await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
		const scrolled = await page.evaluate(() => window.scrollY);
		expect(scrolled).toBeGreaterThan(0);

		const stuck = await toolbar.boundingBox();
		expect(stuck.y).toBe(48);
		const heading = await toolbar.getByRole('heading', { level: 1 }).boundingBox();
		expect(heading.y).toBeGreaterThanOrEqual(48);
		expect(await page.evaluate(() => document.elementFromPoint(200, 24) === document.body)).toBe(true);
	});

	test('page heading sits at the same height on every page, in the browser and in the installed app', async ({ page }) => {
		resetDb();
		await addMonthlyService(page, { name: 'Netflix', amount: '199', dueDay: 15 });

		for (const standalone of [false, true]) {
			const tops = [];
			for (const url of ['/', '/overview/', '/service/', '/category/', '/service/add']) {
				await page.goto(url);
				if (standalone) {
					await page.addStyleTag({ content: STANDALONE });
				}
				const box = await page.getByRole('main').getByRole('heading', { level: 1 }).boundingBox();
				tops.push(box.y);
			}
			expect(Math.max(...tops) - Math.min(...tops), `${standalone ? 'installed' : 'browser'}: ${tops}`).toBeLessThanOrEqual(2);
			if (standalone) {
				expect(Math.min(...tops)).toBeGreaterThanOrEqual(48);
				expect(Math.max(...tops)).toBeLessThanOrEqual(56);
			}
		}
	});
});

test.describe('Mobile tab bar without JavaScript', () => {
	test.use({ viewport: MOBILE, javaScriptEnabled: false });

	test('account panel logs out without JavaScript', async ({ page }) => {
		await page.goto('/sign/in');
		await page.getByLabel('Heslo').fill('kamto');
		await page.getByRole('button', { name: 'Přihlásit se' }).click();
		await expect(page.getByRole('heading', { name: 'Co zaplatit' })).toBeVisible();

		await mainNav(page).getByRole('button', { name: 'Účet' }).click();

		const panel = page.getByRole('dialog', { name: 'Notifikace' });
		await expect(panel).toBeVisible();
		await panel.getByRole('button', { name: 'Odhlásit se' }).click();

		await expect(page).toHaveURL(/\/sign\/in/);
	});
});

test.describe('Desktop layout', () => {
	test.use({ viewport: { width: 1280, height: 800 } });

	test('desktop keeps the header and hides the tab bar', async ({ page }) => {
		await login(page);

		const banner = page.getByRole('banner');
		await expect(banner).toBeVisible();
		await expect(banner.getByRole('navigation', { name: 'Hlavní navigace' })).toBeVisible();
		await expect(page.locator('.tabbar')).toBeHidden();
		await banner.getByRole('button', { name: /^Notifikace/ }).click();
		await expect(page.getByRole('dialog', { name: 'Notifikace' })).toBeVisible();
		await expect(page.getByRole('button', { name: 'Odhlásit se' })).toHaveCount(1);
	});
});
