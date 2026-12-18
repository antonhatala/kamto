# Floating navigace dole (mobil) — návrh

Datum: 2026-12-18 · Stav: schváleno uživatelem, implementováno

## Proč

V nainstalované appce (Přidat na plochu) iOS 26/27 kreslí přes horní okraj obrazovky průsvitný
rozmazaný pruh, který sahá i pod stavový řádek (na iPhonu uživatele cca 45 pt pod horní hranu
stránky). Z DOM ho vypnout nejde (WebKit bug 301994). Hlavička s logem, zvonečkem a „Odhlásit se"
v něm leží, a je proto rozmazaná. Cíl: v té zóně nesmí být nic důležitého, a navigace má být
pod palcem — floating lišta dole „jako Instagram".

## Cíle

- Na mobilu (< `sm`) plovoucí lišta (pill) dole se **5 ikonami bez popisků**: Co zaplatit, Přehledy,
  Služby, Kategorie, Účet.
- Na mobilu žádná horní hlavička — stránka začíná rovnou nadpisem.
- Nic interaktivního ani čitelného neleží v rozmazané zóně iOS (v nainstalované appce).

## Ne-cíle

- Desktop (≥ `sm`) se nemění — horní hlavička s logem, textovým menu, zvonečkem a odhlášením zůstává.
- Žádné skrývání lišty při scrollu, animace přechodů ani SPA navigace.
- Neměnit `viewport-fit` / `apple-mobile-web-app-status-bar-style` (iOS je čte jen při instalaci —
  vynutilo by to přeinstalaci appky a nic by neřešilo).
- Žádný dark mode.

## Anti-cíle (selhání, i kdyby to „fungovalo")

- Ikona bez přístupného jména nebo aktivní stav rozlišený jen barvou.
- Poslední položka stránky schovaná pod lištou bez možnosti ji odscrollovat.
- Odhlášení na mobilu nedostupné bez JS.

## Varianty (zvažované)

- **A** — tenká horní lišta (logo, zvoneček, odhlásit) posunutá pod zónu blur + pill se 4 sekcemi
  s popisky. Nejmenší změna, ale nahoře zabírá nejvíc místa.
- **B** — nahoře nic; pill se 4 sekcemi s popisky + samostatné kulaté tlačítko se zvonečkem
  (panel obsahuje i odhlášení).
- **C** — nahoře nic; jeden pill s 5 ikonami bez popisků (pátá „Účet"). **Zvoleno uživatelem**
  (nejčistší, nejblíž Instagramu; cena: význam ikon Přehledy/Kategorie není na první pohled zřejmý
  — kompenzuje `aria-label` + `title`).

## Rozhodnuté

- Varianta C, jen pro mobil; desktop beze změny.
- Pátá ikona „Účet" otevře panel s notifikacemi (dnešní panel zvonečku) a v něm na mobilu
  „Odhlásit se".

## Volby orchestrátoru (uživatel může vetovat)

- **Ikona účtu** = obecná silueta osoby (aplikace nezná jméno, iniciála v maketě byla jen ilustrace).
- **Přístupnost:** každá ikona má `aria-label` (dnešní texty položek) a `title`; aktivní položka má
  tónovaný „pill" pod ikonou (tvar, ne jen barva) + `aria-current="page"`. Cílová plocha ≥ 44 × 44 pt.
- **Vzhled lišty:** bílá průsvitná s `backdrop-blur`, jemný okraj a stín, `rounded-full`, vycentrovaná,
  odsazená od spodní hrany o `max(0.75rem, env(safe-area-inset-bottom))`. Aktivní = `accent-50`
  podklad + `accent-700` ikona, neaktivní `stone-500`.
- **Bez duplicity markupu:** 4 položky menu se generují z jednoho seznamu pro horní (desktop) i dolní
  (mobil) navigaci; ikony jako `{define}` v jedné šabloně.
- **Panel:** `#push-panel` se přesune z hlavičky na konec `<body>` (hlavička je na mobilu
  `display:none` a popover uvnitř skrytého předka by se nemusel vykreslit). Otevírá ho zvoneček
  (desktop) i ikona Účet (mobil). Přístupné jméno panelu zůstává „Notifikace"; odhlašovací formulář
  v panelu je jen na mobilu. Ikona Účet nenese stav notifikací (stav ukazuje panel), takže
  `initPushToggle()` se nemění.
- **Zóna blur:** CSS proměnná (0 v prohlížeči, změřená hodnota v `@media (display-mode: standalone)`)
  — přidá horní odsazení obsahu a posune `top` lepících lišt (přepínač měsíce na Co zaplatit,
  lišty Služby/Kategorie), aby se lepily pod zónu blur, ne do ní. Hodnota se změří v simulátoru
  (iOS 26.5) na nainstalované appce.
- **Spodní odsazení** obsahu na mobilu, aby šla poslední položka odscrollovat nad lištu.
- **PWA:** bump `CACHE_VERSION`. Dokumentace: CLAUDE.md (design tokeny/komponenty), NOTES.md
  (zóna blur, proč žádný viewport-fit).

## Nechává se na builderovi

- Konkrétní SVG ikony (jednotný styl, stroke 2, 24 px viewBox).
- Přesné rozměry pillu a ikon v mezích výše.
- E2E: mobilní viewport — lišta viditelná a hlavička skrytá, navigace mezi sekcemi, `aria-current`,
  panel Účet → Odhlásit se; poslední položka dlouhé stránky nad lištou. Desktopové testy beze změny.

## Pořadí

Oprava heatmapy (hotová, necommitnutá) jde jako samostatný commit první, po kontrole uživatele
v simulátoru. Floating navigace je další increment přes plnou rotaci týmu.

## Odchylky při implementaci

- Přístupné jméno ikon lišty je skrytý `sr-only` text, ne `aria-label` (`aria-label="Kategorie"`
  kolidoval s popiskem selectu Kategorie ve formuláři služby).
- Lepicí lišty (`.page-toolbar`) se lepí k `top-0` a pozadím vyplní zónu blur místo `top: --top-inset`
  (nález QA: nad visící lištou projížděl obsah). Záporný `margin-top` jen v rozsahu `pt-6` `<main>`,
  aby lišta v klidu nepřekryla flash zprávu (nález master).
- `CACHE_VERSION` skončil na `kamto-static-v12` místo v9 z plánu — mezistavy se během iterací
  dostaly do cache zařízení, každý další stav CSS potřeboval nový bump.
- Aktivní položka má `accent-100` místo `accent-50` (nález QA: slabý kontrast podkladu).
- `html { scroll-padding-bottom }` pod `sm`, aby fokus z klávesnice nezajel pod lištu (nález QA).
- Lišta 1.25rem nad spodní hranou (místo 0.75rem) kvůli domovskému indikátoru v nainstalované appce.
- Mobilní push test v `95-push-notifications.spec.js` přepsán: na mobilu zvoneček záměrně není,
  panel se otevírá přes Účet.
