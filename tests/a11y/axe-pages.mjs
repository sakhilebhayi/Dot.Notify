// EA-5: an automated accessibility check of Dot.Notify's pages, signed in, in both themes and at phone and desktop
// width. Run by the a11y job in .github/workflows/ci.yml against `php artisan serve` with a throwaway local account on a
// scratch database. Fails on any serious or critical WCAG 2.2 A/AA violation. An automated scan is not proof of full
// accessibility; it stops regressions. Screenshots go to $SHOTS when set.
//   BASE=http://127.0.0.1:8000 EMAIL=... PASSWORD=... TEAM_ID=2 UNSUBSCRIBE=<signed path> node tests/a11y/axe-pages.mjs
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';

const base = process.env.BASE ?? 'http://127.0.0.1:8000';
const signedIn = ['/dashboard', '/connected-apps', '/search?q=invoice', '/user/profile', `/teams/${process.env.TEAM_ID ?? 2}`];
const open = ['/', '/terms-of-service', '/privacy-policy', '/cookies', ...(process.env.UNSUBSCRIBE ? [process.env.UNSUBSCRIBE] : [])];
const variants = [
    { name: 'desktop-light', viewport: { width: 1280, height: 900 }, colorScheme: 'light' },
    { name: 'desktop-dark', viewport: { width: 1280, height: 900 }, colorScheme: 'dark' },
    { name: 'phone-light', viewport: { width: 375, height: 812 }, colorScheme: 'light' },
    { name: 'phone-dark', viewport: { width: 375, height: 812 }, colorScheme: 'dark' },
];

const browser = await chromium.launch();
let failures = 0;

async function check(page, variant, path) {
    const response = await page.goto(`${base}${path}`, { waitUntil: 'networkidle' });
    if (!response || response.status() >= 400) {
        console.log(`FAIL ${variant.name} ${path}: HTTP ${response?.status()}`);
        failures++;
        return;
    }
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    if (overflow > 1) {
        console.log(`FAIL ${variant.name} ${path}: page scrolls sideways by ${overflow}px`);
        failures++;
    }
    if (process.env.SHOTS) {
        await page.screenshot({ path: `${process.env.SHOTS}/${variant.name}${path.replace(/[^a-z0-9]+/gi, '_').slice(0, 60)}.png`, fullPage: true });
    }
    const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
    const blocking = result.violations.filter((v) => ['serious', 'critical'].includes(v.impact));
    const minor = result.violations.filter((v) => !['serious', 'critical'].includes(v.impact));
    if (blocking.length > 0) {
        failures += blocking.length;
        for (const v of blocking) {
            console.log(`FAIL ${variant.name} ${path}: ${v.id} (${v.impact}) x${v.nodes.length}: ${v.nodes.slice(0, 3).map((n) => n.target.join(' ')).join(' | ')}`);
        }
    } else {
        console.log(`ok   ${variant.name} ${path}${minor.length ? ` (minor: ${minor.map((v) => v.id).join(', ')})` : ''}`);
    }
}

for (const variant of variants) {
    const context = await browser.newContext({ viewport: variant.viewport, colorScheme: variant.colorScheme });
    const page = await context.newPage();

    for (const path of open) {
        await check(page, variant, path);
    }

    await page.goto(`${base}/login`);
    await page.fill('input[name=email]', process.env.EMAIL);
    await page.fill('input[name=password]', process.env.PASSWORD);
    await Promise.all([page.waitForURL(/\/dashboard/), page.click('button[type=submit]')]);

    for (const path of signedIn) {
        await check(page, variant, path);
    }

    await context.close();
}

await browser.close();
console.log(failures === 0 ? 'axe: no serious or critical violations' : `axe: ${failures} serious or critical violation(s)`);
process.exit(failures === 0 ? 0 : 1);
