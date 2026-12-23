import assert from 'node:assert/strict';
import { mkdir, readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import path from 'node:path';

const runnerTemp = process.env.RUNNER_TEMP;
assert.ok(runnerTemp && process.env.GITHUB_ACTIONS === 'true');
const require = createRequire(path.join(runnerTemp, 'assessment360-browser-tool', 'package.json'));
const { chromium } = require('playwright-core');
const fixture = JSON.parse(await readFile(path.join(runnerTemp, 'assessment360-browser.json'), 'utf8'));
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
    await chooseCategory(items.first(), 'QA Rekan Konfigurabel');
    await page.waitForFunction(() => document.querySelector('.fi-modal-open .fi-fo-repeater-item input[id$=".minimum"]')?.value === '1');
    assert.equal(await modal.locator('input[id$=".anonymity_threshold"]').count(), 0);
    assert.equal(await items.first().locator('input[id$=".weight"]').inputValue(), '45');
    assert.equal(await items.first().locator('input[id$=".minimum"]').inputValue(), '1');
    await items.first().getByText('Minimum penilai: 1.', { exact: false }).waitFor();
    await items.first().getByText('identitasnya dapat disimpulkan', { exact: false }).waitFor();
    await modal.getByRole('button', { name: 'Tambah kategori penilai', exact: true }).click();
    await items.nth(1).waitFor({ state: 'visible' });
    await chooseCategory(items.nth(1), 'QA Atasan Konfigurabel');
    await items.nth(1).getByText('Tidak anonim: skor kelompok kecil', { exact: false }).waitFor();
    assert.equal(await items.nth(1).locator('input[id$=".weight"]').inputValue(), '45');
    assert.equal(await items.nth(1).locator('input[id$=".minimum"]').inputValue(), '1');
    assert.equal(await items.nth(1).locator('select[id$=".relationship_policy.type"]').inputValue(), 'direct_supervisor');
    assert.equal(await items.nth(1).locator('input[id$=".relationship_policy.maximum"]').inputValue(), '1');
    await items.first().locator('select[id$=".relationship_policy.type"]').selectOption('same_position');
    await items.first().getByText('Izinkan lintas unit', { exact: true }).waitFor({ state: 'visible' });
    await items.first().locator('input[id$=".relationship_policy.target"]').fill('5');
    await items.first().locator('input[id$=".relationship_policy.maximum"]').fill('6');
    await items.first().locator('select[id$=".relationship_policy.type"]').scrollIntoViewIfNeeded();
    await page.screenshot({ path: path.join(screenshots, 'reviewer-relationship-policy-desktop.png') });

    await modal.getByRole('button', { name: 'Tambah kategori penilai', exact: true }).click();
    await items.nth(2).waitFor({ state: 'visible' });
    await chooseCategory(items.nth(2), 'QA Penilaian Diri');
    await page.waitForFunction(() => {
        const rows = document.querySelectorAll('.fi-modal-open .fi-fo-repeater-item');
        return rows.length >= 3 && rows[2].querySelector('input[id$=".weight"]')?.value === '10'
            && rows[2].querySelector('input[id$=".minimum"]')?.value === '1';
    });
    await modal.getByText('Total bobot: 100% / 100%', { exact: false }).waitFor({ state: 'visible' });
    // Prove that template-level overrides can change the single minimum without a separate threshold.
    await items.first().locator('input[id$=".minimum"]').fill('4');
    await items.first().locator('input[id$=".weight"]').click();
    await items.first().getByText('Minimum penilai: 4.', { exact: false }).waitFor();
    await items.first().locator('input[id$=".weight"]').fill('40');
    await items.first().locator('input[id$=".minimum"]').click();
    await modal.getByText('Total bobot: 95% / 100%', { exact: false }).waitFor({ state: 'visible' });
    await modal.locator('button[type=submit]').first().click();
    await modal.getByText('Total bobot kategori harus 100.', { exact: true }).waitFor({ state: 'visible' });
    await page.screenshot({ path: path.join(screenshots, 'scoring-policy-invalid-desktop.png') });
    await page.setViewportSize({ width: 390, height: 844 });
    await modal.getByText('Total bobot kategori harus 100.', { exact: true }).scrollIntoViewIfNeeded();
    await page.screenshot({ path: path.join(screenshots, 'scoring-policy-invalid-mobile.png') });
    await items.first().locator('select[id$=".relationship_policy.type"]').scrollIntoViewIfNeeded();
    await page.screenshot({ path: path.join(screenshots, 'reviewer-relationship-policy-mobile.png') });
    assert.ok(await modal.evaluate(element => element.scrollWidth <= innerWidth + 2), 'Mobile modal overflow');
    await items.first().locator('input[id$=".weight"]').fill('45');
    await items.first().locator('input[id$=".minimum"]').click();
    await modal.getByText('Total bobot: 100% / 100%', { exact: false }).waitFor({ state: 'visible' });
    await modal.locator('button[type=submit]').first().click();
    await modal.waitFor({ state: 'hidden' });
    await page.getByRole('row').filter({ hasText: 'QA Template Validasi Browser' }).waitFor({ state: 'visible' });
    const createdPolicy = page.getByRole('row').filter({ hasText: 'QA Template Validasi Browser' });
    await createdPolicy.getByRole('button', { name: /Ubah|Edit/i }).click();
    await items.first().locator('select[id$=".relationship_policy.type"]').waitFor();
    assert.equal(await items.first().locator('select[id$=".relationship_policy.type"]').inputValue(), 'same_position');
    assert.equal(await items.first().locator('input[id$=".relationship_policy.target"]').inputValue(), '5');
    assert.equal(await items.first().locator('input[id$=".relationship_policy.maximum"]').inputValue(), '6');
    await modal.getByRole('button', { name: 'Batal', exact: true }).click();

    // A separate participant fixture is used so the existing full browser suite can still
    // verify the original unconfigured employee states. Reproduce fast submit in a modal.
    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.goto(fixture.policyParticipantUrl);
    const participantRow = page.getByRole('row').filter({ hasText: 'QA Peserta Kebijakan' });
    await participantRow.getByRole('button', { name: 'Atur', exact: true }).click();
    const participantModal = page.locator('.fi-modal-window:visible').filter({ has: page.getByTestId('participant-template-field') }).last();
    const participantItems = participantModal.locator('.fi-fo-repeater-item');
    if (await participantItems.count() === 0) {
        await participantModal.getByRole('button', { name: 'Tambah kategori penilai', exact: true }).click();
    }
    await chooseCategory(participantItems.first(), 'QA Rekan Konfigurabel');
    await page.waitForFunction(() => document.querySelector('.fi-modal-open .fi-fo-repeater-item input[id$=".weight"]')?.value === '45');
    await participantItems.first().locator('input[id$=".weight"]').fill('100');
    await participantModal.getByRole('button', { name: 'Simpan konfigurasi', exact: true }).click();
    await participantRow.getByText('Khusus peserta', { exact: true }).waitFor();
    await participantModal.waitFor({ state: 'hidden' });
    await participantRow.getByRole('button', { name: 'Atur', exact: true }).click();
    await participantItems.first().locator('input[id$=".weight"]').waitFor();
    assert.equal(await participantItems.first().locator('input[id$=".weight"]').inputValue(), '100');
    assert.equal(await participantItems.first().locator('input[id$=".minimum"]').inputValue(), '1');
    assert.equal(await participantModal.locator('input[id$=".anonymity_threshold"]').count(), 0);
    await participantItems.first().getByText('identitasnya dapat disimpulkan', { exact: false }).waitFor();
    await page.screenshot({ path: path.join(screenshots, 'participant-policy-override.png') });
    await participantModal.getByRole('button', { name: 'Batal', exact: true }).click();
    console.log('PASS participant policy override saved with a single immediate submit click');
    assert.deepEqual(errors, []);
    console.log('PASS configurable scoring: copied defaults, weighted self, unified minimum override, visible validation and mobile save');
} catch (error) {
    await page.screenshot({ path: path.join(screenshots, 'scoring-policy-qa-failure.png') }).catch(() => {});
    console.log('Modal QA state:', await page.locator('.fi-modal-window:visible').evaluateAll(nodes => nodes.map(node => ({ heading: node.querySelector('.fi-modal-heading')?.textContent?.trim(), inputIds: [...node.querySelectorAll('input')].map(input => input.id) }))));
    throw error;
} finally {
    await browser.close();
}
