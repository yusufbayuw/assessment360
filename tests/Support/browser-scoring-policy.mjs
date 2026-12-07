import assert from 'node:assert/strict';
import { mkdir } from 'node:fs/promises';
import { createRequire } from 'node:module';
import path from 'node:path';

const runnerTemp = process.env.RUNNER_TEMP;
assert.ok(runnerTemp && process.env.GITHUB_ACTIONS === 'true');
const require = createRequire(path.join(runnerTemp, 'assessment360-browser-tool', 'package.json'));
const { chromium } = require('playwright-core');
const screenshots = path.join(runnerTemp, 'assessment360-browser-evidence');
await mkdir(screenshots, { recursive: true });
const base = process.env.APP_URL ?? 'http://127.0.0.1:8765';
assert.match(base, /^http:\/\/127\.0\.0\.1:[0-9]+$/, 'Browser QA must use an isolated loopback server');

const browser = await chromium.launch({
    executablePath: process.env.BROWSER_QA_CHROME,
    headless: true,
    args: ['--no-sandbox'],
});
const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
page.setDefaultTimeout(25000);
const errors = [];
page.on('pageerror', error => errors.push(error.message));
page.on('response', response => {
    if (response.status() >= 500) errors.push('HTTP ' + response.status() + ' ' + new URL(response.url()).pathname);
});

async function chooseCategory(row, label) {
    const field = row.locator('[data-field-wrapper]').filter({ hasText: 'Kategori' }).first();
    await field.locator('.fi-select-input-btn').first().click();
    await page.getByText(label, { exact: true }).filter({ visible: true }).last().click();
}

try {
    await page.goto(base + '/admin/login');
    await page.locator('input[type=email]').fill('browser-qa@example.test');
    await page.locator('input[type=password]').fill(process.env.BROWSER_QA_PASSWORD);
    await page.locator('button[type=submit]').click();
    await page.waitForURL(url => url.pathname === '/admin' || url.pathname === '/admin/');
    await page.goto(base + '/admin/scoring-policies');
    await page.getByRole('button', { name: 'Buat Template Pembobotan', exact: true }).click();
    const modal = page.locator('.fi-modal-window:visible').filter({ has: page.locator('input[id$=".name"]') }).last();
    const items = modal.locator('.fi-fo-repeater-item');
    await modal.locator('input[id$=".name"]').fill('QA Template Validasi Browser');
    await items.first().waitFor({ state: 'visible' });
    const width = await modal.locator('.fi-fo-repeater').first().evaluate(element => ({
        repeater: element.getBoundingClientRect().width,
        form: element.closest('.fi-modal-content').clientWidth,
    }));
    assert.ok(width.repeater / width.form > .85, 'Repeater must span full modal width: ' + JSON.stringify(width));
    await chooseCategory(items.first(), 'QA Rekan Kerja');
    await items.first().locator('input[id$=".weight"]').fill('90');
    await modal.getByRole('button', { name: 'Tambah kategori penilai', exact: true }).click();
    await items.nth(1).waitFor({ state: 'visible' });
    await chooseCategory(items.nth(1), 'QA Penilaian Diri');
    await page.waitForFunction(() => {
        const rows = document.querySelectorAll('.fi-modal-open .fi-fo-repeater-item');
        return rows.length >= 2 && rows[1].querySelector('input[id$=".weight"]')?.value === '0'
            && rows[1].querySelector('input[id$=".minimum"]')?.value === '1';
    });
    await modal.getByText('Total bobot: 90% / 100%', { exact: false }).waitFor({ state: 'visible' });
    await modal.locator('button[type=submit]').first().click();
    await modal.getByText('Total bobot kategori harus 100.', { exact: true }).waitFor({ state: 'visible' });
    await page.screenshot({ path: path.join(screenshots, 'scoring-policy-invalid-desktop.png') });
    await page.setViewportSize({ width: 390, height: 844 });
    await modal.getByText('Total bobot kategori harus 100.', { exact: true }).scrollIntoViewIfNeeded();
    await page.screenshot({ path: path.join(screenshots, 'scoring-policy-invalid-mobile.png') });
    assert.ok(await modal.evaluate(element => element.scrollWidth <= innerWidth + 2), 'Mobile modal overflow');
    await items.first().locator('input[id$=".weight"]').fill('100');
    await items.first().locator('input[id$=".minimum"]').click();
    await modal.getByText('Total bobot: 100% / 100%', { exact: false }).waitFor({ state: 'visible' });
    await modal.locator('button[type=submit]').first().click();
    await modal.waitFor({ state: 'hidden' });
    await page.getByRole('row').filter({ hasText: 'QA Template Validasi Browser' }).waitFor({ state: 'visible' });
    assert.deepEqual(errors, []);
    console.log('PASS scoring policy modal: full-width repeater, automatic self values, visible validation, mobile correction and save');
} catch (error) {
    await page.screenshot({ path: path.join(screenshots, 'scoring-policy-qa-failure.png') }).catch(() => {});
    console.log('Modal QA state:', await page.locator('.fi-modal-window:visible').evaluateAll(nodes => nodes.map(node => ({ heading: node.querySelector('.fi-modal-heading')?.textContent?.trim(), inputIds: [...node.querySelectorAll('input')].map(input => input.id) }))));
    throw error;
} finally {
    await browser.close();
}
