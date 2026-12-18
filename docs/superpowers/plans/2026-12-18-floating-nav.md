# Floating navigace dole (mobil) — implementační plán

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Na mobilu nahradit horní hlavičku plovoucí lištou s 5 ikonami dole a v nainstalované iOS appce dostat obsah z rozmazané zóny pod stavovým řádkem.

**Architecture:** Jediná změna struktury je v `app/Templates/@layout.latte`: hlavička je jen pro `sm+`, mobilní `<nav>` je `fixed` dole a panel `#push-panel` se stěhuje na konec `<body>`, aby ho mohl otevřít zvoneček (desktop) i ikona Účet (mobil). Položky menu se generují z jednoho seznamu pro obě navigace. Odsazení od zóny blur řídí jedna CSS proměnná `--top-inset` (0 všude, nenulová jen v `display-mode: standalone` na mobilní šířce).

**Tech Stack:** Latte 3.1, Tailwind v4 (`src/css/app.css` → `www/css/app.css`), nativní Popover API, Playwright e2e v Dockeru.

**Spec:** `docs/superpowers/specs/2026-12-18-floating-nav-design.md`

## Global Constraints

- Žádné komentáře v kódu (PHP, Latte, CSS, JS); odsazení tabulátory; texty UI česky, identifikátory anglicky.
- Žádný inline `<script>`, žádný nový JS — CSP `script-src 'self'` musí dál platit; `initPushToggle()` se nemění.
- Žádný dark mode; barvy jen z tokenů (`stone`, `accent-*`), aktivní stav nikdy jen barvou.
- Desktop (≥ `sm` = 40rem) vizuálně i v DOM chování beze změny (e2e 20/50/95 musí projít bez úprav).
- `viewport-fit` ani `apple-mobile-web-app-status-bar-style` se nepřidávají.
- Bump `CACHE_VERSION` v `www/sw.js` na `kamto-static-v9` (v8 patří opravě heatmapy, která jde samostatným commitem dřív).
- Po buildu CSS: `docker compose run --rm node npm run css`. E2E se spouští s `--no-deps`, pokud nginx běží s jiným mapováním portu.
- Commit bez co-author traileru, dělá ho orchestrátor po `master` ✓ a po kontrole uživatele v simulátoru.

## Review Focus

- Nainstalovaná appka na iOS: nadpis stránky ani lepicí lišta nesmí ležet v zóně blur (cca 45 pt pod horní hranou stránky) — ověřit v simulátoru (Task 2, krok ověření).
- Konec dlouhé stránky (seznam služeb, plateb) musí jít odscrollovat celý nad lištu — e2e v Task 1.
- iPhone SE (320 pt): lišta se vejde a nepřetéká — e2e v Task 1.
- Klávesnice: každá ikona má viditelný focus ring a přístupné jméno — e2e v Task 1 (jména), focus ring kontroluje reviewer.
- Bez JS jde na mobilu odhlásit (Účet → panel → Odhlásit se) — e2e v Task 1.

---

### Task 1: Mobilní lišta s 5 ikonami + panel Účet

**Files:**
- Modify: `app/Templates/@layout.latte` (hlavička, nová mobilní nav, přesun `#push-panel`, odhlášení v panelu)
- Create: `app/Templates/_navIcons.latte` (`{define navIcon, string $name}` — 5 SVG ikon)
- Modify: `src/css/app.css` (komponentní třídy `.tabbar`, `.tabbar-item`)
- Modify: `www/sw.js` (`CACHE_VERSION` → `kamto-static-v9`)
- Test: `tests/e2e/tests/97-mobile-tabbar.spec.js`

**Interfaces:**
- Produces: mobilní `<nav aria-label="Hlavní navigace" class="tabbar sm:hidden">` s odkazy `Co zaplatit`, `Přehledy`, `Služby`, `Kategorie` (přístupné jméno = text položky, `title` totéž, aktivní má `aria-current="page"`) a tlačítkem `Účet` (`popovertarget="push-panel"`).
- Produces: `#push-panel` jako přímý potomek `<body>` (uvnitř `{if $user->isLoggedIn()}`); na mobilu obsahuje `<form method="post" action="{link Sign:out}">` s tlačítkem „Odhlásit se" (`sm:hidden`).
- Produces: `<header>` má `hidden sm:block`; uvnitř jen desktopová řada (logo, textové menu, zvoneček, odhlásit) — mobilní třídy `order-*`, `flex-wrap`, `w-full overflow-x-auto` odpadají.
- Produces: `<main>` má na mobilu spodní odsazení `pb-28` (na `sm+` původní `sm:py-8`).

- [ ] **Step 1: Napsat failing e2e `97-mobile-tabbar.spec.js`** (viewport 393×852, přihlášení přes `login()` z `helpers.js`)

```js
test('mobile shows bottom tab bar instead of the header', async ({ page }) => {
	await expect(page.getByRole('banner')).toBeHidden();
	const nav = page.getByRole('navigation', { name: 'Hlavní navigace' });
	for (const name of ['Co zaplatit', 'Přehledy', 'Služby', 'Kategorie']) {
		await expect(nav.getByRole('link', { name })).toBeVisible();
	}
	await expect(nav.getByRole('button', { name: 'Účet' })).toBeVisible();
	await expect(nav.getByRole('link', { name: 'Co zaplatit' })).toHaveAttribute('aria-current', 'page');
});

test('tab bar navigates and marks the current section', async ({ page }) => {
	await nav.getByRole('link', { name: 'Přehledy' }).click();
	await expect(page).toHaveURL(/\/overview\//);
	await expect(nav.getByRole('link', { name: 'Přehledy' })).toHaveAttribute('aria-current', 'page');
	await expect(nav.getByRole('link', { name: 'Co zaplatit' })).not.toHaveAttribute('aria-current', 'page');
});

test('account panel logs out on mobile', async ({ page }) => {
	await nav.getByRole('button', { name: 'Účet' }).click();
	const panel = page.getByRole('dialog', { name: 'Notifikace' });
	await panel.getByRole('button', { name: 'Odhlásit se' }).click();
	await expect(page).toHaveURL(/\/sign\/in/);
});

test('account panel logs out without JavaScript', ...);
test('tab bar fits a 320px wide screen', ...);
test('last item of a long page scrolls above the tab bar', ...);
test('desktop keeps the header and hides the tab bar', ...);
```

Aserce pro poslední tři: 320×568 → `boundingBox` lišty má `x >= 0` a `x + width <= 320`; 10 služeb přes UI (`addMonthlyService` vzor z `40-services.spec.js`), `/service/`, scroll na konec → spodní hrana posledního `<li>` < horní hrana lišty; 1280×800 → `banner` viditelný, `navigation 'Hlavní navigace'` v banneru viditelná, lišta (`.tabbar`) skrytá, v `banner` právě jedno viditelné „Odhlásit se". Test bez JS: `test.use({ javaScriptEnabled: false })` v samostatném `describe`, jinak stejný jako „account panel logs out on mobile".

- [ ] **Step 2: Spustit a ověřit, že padá**

Run: `docker compose run --rm e2e sh -c "[ -d node_modules ] || npm ci; npx playwright test tests/97-mobile-tabbar.spec.js --project=chromium"`
Expected: FAIL (`banner` je na mobilu viditelný, `Účet` neexistuje).

- [ ] **Step 3: Implementovat lištu, ikony, přesun panelu a odhlášení v panelu**

Seznam položek jednou ve `@layout.latte`: `{var $navItems = [['Home:default', 'Home:*', 'Co zaplatit', 'pay'], ['Overview:default', 'Overview:*', 'Přehledy', 'overview'], ['Service:default', 'Service:*', 'Služby', 'services'], ['Category:default', 'Category:*', 'Kategorie', 'categories']]}` a z něj `foreach` pro desktopové textové menu i mobilní lištu (odkaz přes `n:href="$target"`, aktivita přes `$presenter->isLinkCurrent($mask)`). Ikony (`pay`, `overview`, `services`, `categories`, `account`): 24px viewBox, `fill="none"`, `stroke="currentColor"`, `stroke-width="2"`, `aria-hidden="true"`, velikost `h-6 w-6`; `{import '_navIcons.latte'}` v layoutu. Třídy v `src/css/app.css` (`@layer components`):
`.tabbar` = `fixed inset-x-0 mx-auto w-max z-40 flex items-center gap-1 rounded-full border border-stone-200/80 bg-white/85 p-1.5 shadow-lg shadow-stone-900/10 backdrop-blur-md` + `bottom: max(0.75rem, env(safe-area-inset-bottom))`;
`.tabbar-item` = `flex h-11 w-12 items-center justify-center rounded-full text-stone-500 transition hover:text-stone-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-300`, aktivní `[aria-current=page]` → `bg-accent-50 text-accent-700`. Panel `#push-panel` beze změny tříd a obsahu, jen přesunutý; za `<button data-push-action>` přidat `sm:hidden` blok s oddělovačem (`border-t border-stone-200 pt-3`) a formulářem „Odhlásit se" (`btn-ghost w-full justify-center`). `CACHE_VERSION` → `kamto-static-v9`.

- [ ] **Step 4: Build CSS a spustit test**

Run: `docker compose run --rm node npm run css && docker compose run --rm e2e sh -c "npx playwright test tests/97-mobile-tabbar.spec.js --project=chromium"`
Expected: PASS (7 testů).

- [ ] **Step 5: Celá e2e sada + composer test**

Run: `docker compose run --rm e2e` a `docker compose run --rm composer test`
Expected: vše zelené, beze změny ve stávajících spec souborech.

- [ ] **Step 6: Dokumentace** — CLAUDE.md (komponentní třídy `.tabbar`/`.tabbar-item`, mobilní navigace, `#push-panel` mimo hlavičku), NOTES.md (proč je panel mimo hlavičku; lišta jen < `sm`).

### Task 2: Odsazení od zóny blur v nainstalované appce

**Files:**
- Modify: `src/css/app.css` (`@layer base`: `--top-inset`)
- Modify: `app/Templates/@layout.latte` (`<body>` horní odsazení)
- Modify: `app/Templates/Home/default.latte:90`, `app/Templates/Category/default.latte:4`, `app/Templates/Service/default.latte:12` (`top-0` → `top-(--top-inset)`)
- Modify: `docs/NOTES.md`

**Interfaces:**
- Consumes: layout z Task 1 (hlavička skrytá na mobilu).
- Produces: CSS proměnná `--top-inset` na `:root` — `0px`; v `@media (display-mode: standalone) and (width < 40rem)` hodnota změřená v simulátoru (výchozí odhad `3rem`).

- [ ] **Step 1: Definovat `--top-inset`, `<body class="… pt-(--top-inset)">`, lepicí lišty `top-(--top-inset)`**

- [ ] **Step 2: Regrese v prohlížeči** — `docker compose run --rm e2e` zelené (v Chromiu je `--top-inset` 0, nic se nesmí posunout).

- [ ] **Step 3: Ověření v simulátoru (iOS 26.5, iPhone 17 Pro)** — Safari → `http://localhost:8090` → Sdílet → Přidat na plochu → otevřít z plochy. Na Co zaplatit (nahoře i po scrollu, kdy se lepí přepínač měsíce), Služby, Kategorie: nadpis i lepicí lišta ostré, rozmazaná zóna kryje jen prázdné pozadí. Pokud ne, upravit hodnotu `--top-inset` a zopakovat (změna CSS ⇒ znovu bump `CACHE_VERSION`, jinak SW servíruje starý mezistav — viz NOTES).

- [ ] **Step 4: NOTES.md** — zóna blur iOS 26+ v nainstalované appce (WebKit bug 301994), `--top-inset` jen standalone + mobil, proč ne `viewport-fit`/status-bar meta (čtou se jen při instalaci).

### Po obou úkolech

Rotace: `e2e` (proklik) → `security` ∥ `code-reviewer` ∥ `qa` → opravy → `master` → kontrola uživatele v simulátoru → commit (nejdřív samostatně oprava heatmapy z `heatmap-fix.patch`, pak tento increment).
