import assert from 'node:assert/strict';
import { readFile, mkdir } from 'node:fs/promises';
import { createRequire } from 'node:module';
import path from 'node:path';

const runnerTemp = process.env.RUNNER_TEMP;
assert.ok(runnerTemp && process.env.GITHUB_ACTIONS === 'true');
const require = createRequire(path.join(runnerTemp, 'assessment360-browser-tool', 'package.json'));
const { chromium } = require('playwright-core');
const fixture = JSON.parse(await readFile(path.join(runnerTemp, 'assessment360-browser.json'), 'utf8'));
const qa = fixture.taskContinuity;
const base = process.env.APP_URL;
assert.match(base, /^http:\/\/127\.0\.0\.1:[0-9]+$/);
const screenshots = path.join(runnerTemp, 'assessment360-browser-evidence');
await mkdir(screenshots, { recursive: true });
const browser = await chromium.launch({ executablePath: process.env.BROWSER_QA_CHROME, headless: true, args: ['--no-sandbox'] });
const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
page.setDefaultTimeout(25000);
const errors = [];
page.on('pageerror', error => errors.push(error.message));
page.on('response', response => {
    if (response.status() >= 500) errors.push('HTTP ' + response.status() + ' ' + new URL(response.url()).pathname);
});

async function open(url) {
    assert.ok((await page.goto(url, { waitUntil: 'domcontentloaded' }))?.ok());
    await page.waitForFunction(() => Boolean(window.Livewire && window.Alpine));
}

try {
    await open(base + '/admin/login');
    await page.locator('input[type=email]').fill('browser-qa@example.test');
    await page.locator('input[type=password]').fill(process.env.BROWSER_QA_PASSWORD);
    await page.locator('button[type=submit]').click();
    await page.waitForURL(url => url.pathname === '/admin' || url.pathname === '/admin/');

    await open(base + '/admin?period=' + fixture.reportPeriod);
    await page.getByRole('link', { name: 'Pengolahan dan publikasi', exact: true }).click();
    await page.waitForURL(url => url.pathname === '/admin/process-results');
    assert.equal(new URL(page.url()).searchParams.get('filters[id][value]'), String(fixture.reportPeriod));
    await page.locator('tbody.fi-ta-records tr.fi-ta-row').filter({ hasText: qa.periodName }).waitFor();
    assert.equal(await page.locator('tbody.fi-ta-records tr.fi-ta-row').count(), 1);
    await page.screenshot({ path: path.join(screenshots, 'sim01-filtered-period.png'), animations: 'disabled' });
    await page.locator('button[wire\\:click*="removeTableFilter"]').filter({ visible: true }).first().click();
    await page.locator('tbody.fi-ta-records tr.fi-ta-row').filter({ hasText: 'QA Tinjau Publikasi' }).waitFor();
    assert.ok(await page.locator('tbody.fi-ta-records tr.fi-ta-row').count() > 1);

    await open(base + '/admin?period=' + fixture.reportPeriod);
    await page.getByRole('link', { name: 'Kelola periode terpilih', exact: true }).click();
    await page.waitForURL(url => url.pathname === '/admin/assessment-periods');
    await page.locator('tbody.fi-ta-records tr.fi-ta-row').filter({ hasText: qa.periodName }).waitFor();
    assert.equal(await page.locator('tbody.fi-ta-records tr.fi-ta-row').count(), 1);
    console.log('PASS SIM-01 selected period, filtered results/preparation, and clearing filter');

    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
        await open(qa.otherReportUrl);
        await page.getByRole('link', { name: 'Buat Tindak Lanjut', exact: true }).click();
        await page.waitForURL(url => url.pathname === '/admin/development-plans');
        const createModal = page.locator('.fi-modal-window:visible').filter({ hasText: 'Pegawai dan Periode' });
        await createModal.waitFor();
        await createModal.getByRole('button', { name: 'Pegawai dan Periode', exact: true }).getByText(qa.otherParticipantLabel, { exact: true }).waitFor({ state: 'visible' });
        await page.waitForFunction(() => document.documentElement.scrollWidth <= innerWidth + 2);
        await page.screenshot({ path: path.join(screenshots, 'sim05-create-' + width + '.png'), animations: 'disabled' });

        await open(fixture.reportUrl);
        await page.getByRole('link', { name: 'Kelola Tindak Lanjut', exact: true }).click();
        await page.waitForURL(url => url.pathname === '/admin/development-plans');
        const editModal = page.locator('.fi-modal-window:visible').filter({ hasText: 'Judul Rencana' });
        await editModal.waitFor();
        await editModal.locator('input').filter({ visible: true }).first().waitFor();
        await page.waitForFunction(() => [...document.querySelectorAll('.fi-modal-window input')].some(input => input.value === 'QA Rencana Pengembangan'));
        await page.waitForFunction(() => document.documentElement.scrollWidth <= innerWidth + 2);
        await page.screenshot({ path: path.join(screenshots, 'sim05-existing-' + width + '.png'), animations: 'disabled' });
        console.log('PASS SIM-05 prefilled create and existing plan at ' + width + ' px');
    }
    assert.deepEqual(errors, []);
} finally {
    await browser.close();
}
