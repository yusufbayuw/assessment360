import assert from 'node:assert/strict';
import { readFile, mkdir } from 'node:fs/promises';
import { createRequire } from 'node:module';
import path from 'node:path';

const runnerTemp = process.env.RUNNER_TEMP;
assert.ok(runnerTemp && process.env.GITHUB_ACTIONS === 'true');
assert.equal(process.env.CACHE_STORE, 'database', 'HTTP requests must share the rate-limiting cache');
const require = createRequire(path.join(runnerTemp, 'assessment360-browser-tool', 'package.json'));
const { chromium, request } = require('playwright-core');
const fixture = JSON.parse(await readFile(path.join(runnerTemp, 'assessment360-browser.json'), 'utf8'));
const screenshots = path.join(runnerTemp, 'assessment360-browser-evidence');
await mkdir(screenshots, { recursive: true });
const base = process.env.APP_URL ?? 'http://127.0.0.1:8765';
assert.match(base, /^http:\/\/127\.0\.0\.1:[0-9]+$/, 'Browser QA must use an isolated loopback server');

// Submit genuine CSRF-protected logins concurrently from distinct cookie jars on loopback.
// An in-memory array cache would not share counters across HTTP requests.
assert.equal(fixture.sharedIpAccounts.length, 36);
const clients = await Promise.all(fixture.sharedIpAccounts.map(() => request.newContext({ baseURL: base })));
try {
    const tokens = await Promise.all(clients.map(async client => {
        const response = await client.get('/');
        assert.equal(response.status(), 200);
        const token = (await response.text()).match(/name="_token" value="([^"]+)"/)?.[1];
        assert.ok(token, 'Reviewer login must expose a CSRF token');
        return token;
    }));
    const started = Date.now();
    const responses = await Promise.all(clients.map((client, i) => client.post('/masuk', {
        form: { _token: tokens[i], ...fixture.sharedIpAccounts[i] },
        maxRedirects: 0,
    })));
    assert.ok(Date.now() - started < 60000, 'Shared IP batch must complete within one limiter window');
    const statuses = responses.map(response => response.status());
    assert.ok(statuses.every(status => status === 302), 'Expected every valid login to redirect: ' + statuses.join(','));
    await Promise.all(clients.map(async client => {
        const dashboard = await client.get('/');
        assert.equal(dashboard.status(), 200);
        assert.match(await dashboard.text(), /<h1>Penugasan saya<\/h1>/);
    }));
    console.log('PASS FINAL-01: 36 concurrent HTTP logins with separate sessions from one IP and shared persistent cache');
} finally {
    await Promise.all(clients.map(client => client.dispose()));
}

const browser = await chromium.launch({
    executablePath: process.env.BROWSER_QA_CHROME,
    headless: true,
    args: ['--no-sandbox'],
});
let first;
let stale;
try {
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    first = await context.newPage();
    await first.goto(base + '/admin/login');
    await first.locator('input[type=email]').fill('browser-qa-super_admin@example.test');
    await first.locator('input[type=password]').fill(process.env.BROWSER_QA_PASSWORD);
    await first.locator('button[type=submit]').click();
    await first.waitForURL(url => url.pathname === '/admin' || url.pathname === '/admin/');
    const staleContext = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    stale = await staleContext.newPage();
    await stale.goto(base + '/admin/login');
    await stale.locator('input[type=email]').fill('browser-qa-settings-admin@example.test');
    await stale.locator('input[type=password]').fill(process.env.BROWSER_QA_PASSWORD);
    await stale.locator('button[type=submit]').click();
    await stale.waitForURL(url => url.pathname === '/admin' || url.pathname === '/admin/');
    const openSettings = async page => {
        assert.equal((await page.goto(base + '/admin/settings')).status(), 200);
        await page.waitForFunction(() => Boolean(window.Livewire && window.Alpine));
    };
    const address = page => page.locator('textarea[id$=".organization_address"]');
    const save = page => page.getByRole('button', { name: 'Simpan Pengaturan', exact: true });
    await openSettings(first);
    await openSettings(stale);
    const initial = await address(stale).inputValue();
    const catalogHeading = stale.getByText('Master Tindak Lanjut dan Alasan Administratif', { exact: true });
    const catalogLabels = stale.locator('input[id*="administrative_master_data.development."][id$=".label"]');
    const revealCatalog = async () => {
        if (!await catalogLabels.first().isVisible()) await catalogHeading.click();
        await catalogLabels.first().waitFor({ state: 'visible' });
    };
    await revealCatalog();
    const originalLabels = [await catalogLabels.nth(0).inputValue(), await catalogLabels.nth(1).inputValue()];
    await catalogLabels.nth(0).fill('Draf pelatihan sintetis QA');
    await catalogLabels.nth(1).fill('Draf tindak lanjut sintetis QA');
    await address(first).fill('Alamat terbaru sintetis QA');
    await address(stale).fill('Alamat draf dari tab lama QA');
    await save(first).click();
    await first.getByText('Pengaturan disimpan', { exact: true }).waitFor();

    await save(stale).click();
    const warning = stale.getByText('Pengaturan telah berubah', { exact: true });
    await warning.waitFor();
    assert.equal(await address(stale).inputValue(), 'Alamat draf dari tab lama QA');
    for (const width of [1440, 390]) {
        await stale.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
        assert.ok(await warning.isVisible(), 'Conflict warning must remain visible');
        await stale.waitForFunction(() => document.documentElement.scrollWidth <= innerWidth + 2);
        await stale.screenshot({ path: path.join(screenshots, 'final02-stale-warning-' + width + '.png') });
    }
    const action = (name) => stale.getByRole('button', { name, exact: true });
    const reload = action('Muat ulang pengaturan');
    await reload.scrollIntoViewIfNeeded();
    await stale.screenshot({ animations: 'disabled', path: path.join(screenshots, 'rev04-stale-recovery-390.png') });
    await reload.click();
    const discardHeading = stale.getByRole('heading', { name: 'Buang draf dan muat ulang pengaturan?' });
    await discardHeading.waitFor();
    await warning.waitFor({ state: 'hidden' });
    await stale.screenshot({ animations: 'disabled', path: path.join(screenshots, 'rev04-reload-confirmation-390.png') });
    await action('Pertahankan draf').click();
    await discardHeading.waitFor({ state: 'hidden' });
    await revealCatalog();
    assert.equal(await catalogLabels.nth(0).inputValue(), 'Draf pelatihan sintetis QA');
    assert.equal(await catalogLabels.nth(1).inputValue(), 'Draf tindak lanjut sintetis QA');
    assert.equal(await address(stale).inputValue(), 'Alamat draf dari tab lama QA');
    await reload.click();
    await discardHeading.waitFor();
    await action('Buang draf dan muat ulang').click();
    await stale.getByText('Pengaturan terbaru dimuat', { exact: true }).waitFor();
    await reload.waitFor({ state: 'hidden' });
    await revealCatalog();
    assert.equal(await catalogLabels.nth(0).inputValue(), originalLabels[0]);
    assert.equal(await catalogLabels.nth(1).inputValue(), originalLabels[1]);
    assert.equal(await address(stale).inputValue(), 'Alamat terbaru sintetis QA');
    await address(stale).fill(initial);
    await save(stale).click();
    await stale.getByText('Pengaturan disimpan', { exact: true }).waitFor();
    console.log('PASS FINAL-02: two authenticated administrators, preserved draft, stale save warning on desktop/mobile, reload and save');
    console.log('PASS REV-04 stale recovery: multi-row catalog draft survives cancellation, explicit reload restores current settings');

    await stale.getByText('Pengaturan disimpan', { exact: true }).waitFor({ state: 'hidden' });
    await stale.getByText('Pengaturan terbaru dimuat', { exact: true }).waitFor({ state: 'hidden' });
    const module = (page, value) => page.locator('input[type=checkbox][value="' + value + '"]');
    await module(stale, 'reviewer_portal').uncheck();
    await module(stale, 'results').uncheck();
    await save(stale).click();
    const impactHeading = stale.getByRole('heading', { name: 'Nonaktifkan modul yang berdampak?' });
    await impactHeading.waitFor();
    const impact = stale.getByText(/Portal Penilai: [1-9]\d* periode berstatus terbuka terdampak/);
    await impact.waitFor();
    assert.match(await impact.innerText(), /Hasil dan Laporan: [1-9]\d* konfirmasi belum tuntas dan \d+ klarifikasi belum selesai/);
    for (const width of [390, 1440]) {
        await stale.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
        assert.ok(await stale.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2));
        await stale.screenshot({ animations: 'disabled', path: path.join(screenshots, 'rev04-module-impact-' + width + '.png') });
    }
    await action('Kembali ke pengaturan').click();
    await impactHeading.waitFor({ state: 'hidden' });
    assert.equal(await module(stale, 'reviewer_portal').isChecked(), false);
    assert.equal(await module(stale, 'results').isChecked(), false);
    await openSettings(first);
    assert.equal(await module(first, 'reviewer_portal').isChecked(), true);
    assert.equal(await module(first, 'results').isChecked(), true);
    await save(stale).click();
    await impactHeading.waitFor();
    await action('Nonaktifkan dan simpan').click();
    await stale.getByText('Pengaturan disimpan', { exact: true }).waitFor();
    await impactHeading.waitFor({ state: 'hidden' });
    assert.equal((await first.context().request.get(base + '/')).status(), 404);
    assert.equal((await first.context().request.get(base + '/pegawai')).status(), 404);
    await stale.getByText('Pengaturan disimpan', { exact: true }).waitFor({ state: 'hidden' });
    await module(stale, 'reviewer_portal').check();
    await module(stale, 'results').check();
    await save(stale).click();
    await stale.getByText('Pengaturan disimpan', { exact: true }).waitFor();
    await openSettings(first);
    assert.equal(await module(first, 'reviewer_portal').isChecked(), true);
    assert.equal(await module(first, 'results').isChecked(), true);
    assert.equal((await first.context().request.get(base + '/pegawai')).status(), 200);
    console.log('PASS REV-04 module impact: current counts, cancel preserves persisted settings, confirm disables access, re-enable restores access');

    // REV-01: each administrator uses a distinct cookie jar and the real Filament form.
    const adminContexts = [];
    try {
        const admins = await Promise.all(Array.from({ length: 10 }, async (_, i) => {
            const ctx = await browser.newContext({ viewport: { width: 390, height: 844 } });
            adminContexts.push(ctx);
            const login = await ctx.newPage();
            await login.goto(base + '/admin/login');
            await login.locator('input[type=email]').fill('rev01-admin-' + (i + 1) + '@example.test');
            await login.locator('input[type=password]').fill(process.env.BROWSER_QA_PASSWORD);
            return login;
        }));
        const start = Date.now();
        const times = await Promise.all(admins.map(async login => {
            const began = Date.now();
            await login.locator('button[type=submit]').click();
            await login.waitForURL(url => url.pathname === '/admin' || url.pathname === '/admin/');
            return Date.now() - began;
        }));
        assert.ok(Date.now() - start < 60000, 'Ten valid administrator sign-ins must succeed in one limiter window');
        await admins.at(-1).screenshot({ path: path.join(screenshots, 'rev01-admin-shared-ip-mobile.png') });
        console.log('PASS REV-01: 10 concurrent native admin logins from one shared IP with persistent cache; max=' + Math.max(...times) + 'ms');
    } finally {
        await Promise.all(adminContexts.map(ctx => ctx.close()));
    }

} catch (error) {
    const target = stale ?? first;
    if (target) {
        console.log('Settings textarea IDs:', await target.locator('textarea').evaluateAll(elements => elements.map(element => element.id)).catch(() => []));
        await target.screenshot({ path: path.join(screenshots, 'final02-browser-failure.png') }).catch(() => {});
    }
    throw error;
} finally {
    await browser.close();
}
