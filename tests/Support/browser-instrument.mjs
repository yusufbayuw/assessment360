import assert from 'node:assert/strict';
import { readFile, mkdir } from 'node:fs/promises';
import { createRequire } from 'node:module';
import path from 'node:path';

const runnerTemp = process.env.RUNNER_TEMP;
assert.ok(runnerTemp && process.env.GITHUB_ACTIONS === 'true');
const require = createRequire(path.join(runnerTemp, 'assessment360-browser-tool', 'package.json'));
const { chromium } = require('playwright-core');
const fixture = JSON.parse(await readFile(path.join(runnerTemp, 'assessment360-browser.json'), 'utf8'));
const screenshots = path.join(runnerTemp, 'assessment360-browser-evidence');
await mkdir(screenshots, { recursive: true });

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

const base = 'http://127.0.0.1:8765';
const button = name => page.getByRole('button', { name, exact: true });
const builder = id => base + '/admin/instrument-versions/builder/' + id;
const layout = page.locator('.assessment-builder-layout');

async function open(url) {
    const response = await page.goto(url, { waitUntil: 'domcontentloaded' });
    assert.ok(response?.ok(), 'Page failed: ' + url);
    await page.waitForFunction(() => Boolean(window.Livewire && window.Alpine));
}
async function saveNode(name, field, value, inspectOptions = false) {
    await button(name).click();
    const input = page.getByTestId('builder-node-label');
    await input.waitFor({ state: 'visible' });
    const actualLabel = await input.evaluate(element => Array.from(element.labels ?? [], label => label.textContent.trim()).join(' '));
    assert.match(actualLabel, field, 'The visible editor must retain an associated field label');
    if (inspectOptions) {
        const optionsHeading = page.getByText('Skala dan opsi jawaban', { exact: true });
        const firstOption = page.getByTestId('builder-option-label').first();
        await optionsHeading.waitFor({ state: 'visible' });
        await firstOption.waitFor({ state: 'hidden' });
        await page.screenshot({ path: path.join(screenshots, 'desktop-question-editor.png') });
        await optionsHeading.click();
        await firstOption.waitFor({ state: 'visible' });
        assert.equal(await firstOption.inputValue(), 'Sangat tidak setuju');
        await optionsHeading.click();
        await firstOption.waitFor({ state: 'hidden' });
        console.log('PASS default Likert options are collapsed and editable');
    }
    await input.fill(value);
    await button('Simpan').click();
    await input.waitFor({ state: 'hidden' });
}
async function checkBrandLogo() {
    const logo = page.locator('img.fi-logo:visible').first();
    await logo.waitFor({ state: 'visible' });
    await logo.evaluate(element => element.decode());
    const dimensions = await logo.evaluate(element => {
        const rect = element.getBoundingClientRect();
        return { width: rect.width, height: rect.height, naturalWidth: element.naturalWidth, naturalHeight: element.naturalHeight };
    });
    assert.ok(dimensions.height >= 40 && dimensions.height <= 48, 'Logo must use a proportional 44 px height: ' + JSON.stringify(dimensions));
    assert.ok(Math.abs(dimensions.width / dimensions.height - dimensions.naturalWidth / dimensions.naturalHeight) < .05, 'Logo aspect ratio must be preserved');
    console.log('PASS uploaded brand logo dimensions: ' + JSON.stringify(dimensions));
}

async function checkSectionSpacing(columns, name) {
    const root = page.locator('.assessment-builder-page');
    await root.waitFor({ state: 'visible' });
    const metrics = await root.evaluate(element => {
        const cards = [...element.children].filter(node => node.getBoundingClientRect().height > 0);
        const panes = [...element.querySelector('.assessment-builder-layout').children];
        const rect = node => node.getBoundingClientRect();
        const outerGaps = cards.slice(1).map((card, index) => rect(card).top - rect(cards[index]).bottom);
        const paneGap = panes.length === 2
            ? (rect(panes[1]).left > rect(panes[0]).left ? rect(panes[1]).left - rect(panes[0]).right : rect(panes[1]).top - rect(panes[0]).bottom)
            : -1;
        const help = element.querySelector('.assessment-builder-help');
        const toolbar = element.querySelector('.assessment-builder-section-body .assessment-builder-help + .assessment-builder-actions');
        return { outerGaps, paneGap, helpGap: help && toolbar ? rect(toolbar).top - rect(help).bottom : null };
    });
    const minGap = columns === 2 ? 24 : 16;
    assert.ok(metrics.outerGaps.length > 0 && metrics.outerGaps.every(gap => gap >= minGap - 1), name + ': insufficient vertical card spacing ' + JSON.stringify(metrics));
    assert.ok(metrics.paneGap >= minGap - 1, name + ': insufficient workspace separation ' + JSON.stringify(metrics));
    if (metrics.helpGap !== null) {
        assert.ok(metrics.helpGap >= (columns === 2 ? 16 : 12) - 1, name + ': Excel instructions touch action buttons');
    }
    console.log(name + ' card spacing: ' + JSON.stringify(metrics));
}

async function checkLayout(columns, name) {
    await layout.waitFor({ state: 'visible' });
    await page.evaluate(() => window.scrollTo(0, 0));
    const metrics = await layout.evaluate(element => {
        const rect = element.getBoundingClientRect();
        const overflow = [...element.closest('.assessment-builder-page').querySelectorAll('.fi-section, .assessment-builder-item, .assessment-builder-nav-row, button, [role="status"]')]
            .filter(node => node.getClientRects().length > 0)
            .map(node => {
                const bounds = node.getBoundingClientRect();
                return { label: (node.innerText || node.getAttribute('aria-label') || node.tagName).slice(0, 100), left: bounds.left, right: bounds.right };
            })
            .filter(bounds => bounds.left < -2 || bounds.right > document.documentElement.clientWidth + 2);
        return {
            columns: getComputedStyle(element).gridTemplateColumns.trim().split(/\s+/).length,
            pageWidth: document.documentElement.scrollWidth,
            viewport: innerWidth,
            usableWidth: document.documentElement.clientWidth,
            contentWidth: element.scrollWidth,
            containerWidth: element.clientWidth,
            left: rect.left,
            right: rect.right,
            overflow,
        };
    });
    assert.equal(metrics.columns, columns, name + ': grid column count');
    assert.ok(metrics.pageWidth <= metrics.viewport + 3, name + ': horizontal page overflow ' + JSON.stringify(metrics));
    assert.ok(metrics.contentWidth <= metrics.containerWidth + 3, name + ': horizontal builder overflow ' + JSON.stringify(metrics));
    assert.ok(metrics.left >= -2 && metrics.right <= metrics.usableWidth + 2, name + ': builder clipped by outer Filament layout ' + JSON.stringify(metrics));
    assert.ok(metrics.containerWidth <= metrics.usableWidth + 2, name + ': builder wider than viewport ' + JSON.stringify(metrics));
    assert.deepEqual(metrics.overflow, [], name + ': visible controls clipped outside viewport ' + JSON.stringify(metrics));
    console.log(name + ' layout: ' + JSON.stringify(metrics));
    await checkSectionSpacing(columns, name);
    await page.screenshot({ path: path.join(screenshots, name + '.png'), fullPage: true });
}

try {
    await open(base + '/admin/login');
    await page.locator('input[type=email]').fill('browser-qa@example.test');
    await page.locator('input[type=password]').fill(process.env.BROWSER_QA_PASSWORD);
    await page.locator('button[type=submit]').click();
    await page.waitForURL(url => url.pathname === '/admin' || url.pathname === '/admin/');
    console.log('PASS authenticated SDM browser session');
    await checkBrandLogo();
    const sidebar = page.locator('.fi-sidebar-nav').first();
    await sidebar.waitFor({ state: 'visible' });
    const sidebarPaths = await sidebar.locator('a[href]').evaluateAll(links => links.map(link => new URL(link.href).pathname));
    const expectedWorkflow = [
        '/admin/organizational-units', '/admin/positions', '/admin/employees', '/admin/reviewer-categories',
        '/admin/instrument-templates', '/admin/instrument-versions', '/admin/scoring-policies', '/admin/assessment-periods',
        '/admin/issue-reviewer-accounts', '/admin/reviewer-accounts', '/admin/map-reviewers', '/admin/completion-progress',
        '/admin/process-results', '/admin/aggregate-results', '/admin/unit-analytics', '/admin/development-plans',
        '/admin/report-files', '/admin/import-data',
    ];
    const systemPaths = ['/admin/settings', '/admin/role-permissions', '/admin/users', '/admin/document-templates', '/admin/audit-entries'];
    assert.deepEqual(sidebarPaths.filter(item => expectedWorkflow.includes(item) || systemPaths.includes(item)), expectedWorkflow);
    await page.screenshot({ path: path.join(screenshots, 'workflow-sidebar-sdm.png') });
    console.log('PASS actual SDM sidebar workflow order and restricted system menu absence');

    await open(builder(fixture.empty));
    await checkLayout(2, 'desktop-empty-instrument');
    await page.setViewportSize({ width: 390, height: 844 });
    await open(builder(fixture.empty));
    await checkLayout(1, 'mobile-empty-instrument');
    await page.setViewportSize({ width: 1440, height: 1000 });
    await open(builder(fixture.empty));
    await saveNode('Tambah Dimensi', /Nama Dimensi/, 'QA Integritas');
    await button('Tambah Indikator pada QA Integritas').waitFor();
    await saveNode('Tambah Indikator pada QA Integritas', /Nama Indikator/, 'QA Kejujuran');
    await button('Tambah Pertanyaan pada QA Kejujuran').waitFor();
    await saveNode('Tambah Pertanyaan pada QA Kejujuran', /Pertanyaan/, 'QA Menyampaikan fakta', true);
    await page.getByText('QA Menyampaikan fakta', { exact: false }).first().waitFor();
    await open(builder(fixture.empty));
    await page.locator('.assessment-builder-nav').filter({ hasText: 'QA Kejujuran' }).click();
    await page.getByText('QA Menyampaikan fakta', { exact: false }).first().waitFor();
    await button('Pratinjau').click();
    await page.getByText('Sangat tidak setuju', { exact: true }).waitFor();
    assert.ok(await page.locator('.assessment-builder-preview input[type=radio]').first().isDisabled());
    await button('Tutup Pratinjau').click();
    await button('Tutup Pratinjau').waitFor({ state: 'hidden' });
    await checkLayout(2, 'desktop-editor');
    console.log('PASS contextual creation, default Likert, saved draft reload and disabled preview');

    await open(builder(fixture.large));
    const workspace = page.getByTestId('builder-workspace');
    const firstDimension = page.getByTestId('builder-dimension-0');
    const lastDimension = page.getByTestId('builder-dimension-9');
    const firstIndicator = firstDimension.getByTestId('builder-select-indicator-0-2');
    const lastIndicator = lastDimension.getByTestId('builder-select-indicator-9-2');
    const lastDimensionButton = lastDimension.getByTestId('builder-select-dimension-9');

    async function assertSelection(indicator, dimensionName, expectedCodes, absentCode) {
        await indicator.click();
        await indicator.and(page.locator('[aria-current="true"]')).waitFor({ state: 'visible' });
        await workspace.getByText(dimensionName + ' / Indikator 3 / Daftar pertanyaan', { exact: true }).waitFor();
        for (const code of expectedCodes) {
            await workspace.getByTestId('builder-question-' + code).waitFor({ state: 'visible' });
        }
        assert.equal(await workspace.getByTestId('builder-question-' + absentCode).count(), 0);
        assert.equal(await workspace.getByTestId(/^builder-question-/).count(), expectedCodes.length);
    }

    // Both dimensions can stay expanded. Identical indicator names must resolve
    // to their own parent, even while Livewire is updating the navigation.
    await assertSelection(firstIndicator, 'Dimensi 1', ['pertanyaan_9', 'pertanyaan_10'], 'pertanyaan_100');
    await lastDimensionButton.click();
    await lastDimensionButton.and(page.locator('[aria-current="true"][aria-expanded="true"]')).waitFor({ state: 'visible' });
    await assertSelection(lastIndicator, 'Dimensi 10', ['pertanyaan_99', 'pertanyaan_100'], 'pertanyaan_10');
    await checkLayout(2, 'desktop-large-instrument');
    await page.setViewportSize({ width: 390, height: 844 });
    await open(builder(fixture.large));
    await assertSelection(firstIndicator, 'Dimensi 1', ['pertanyaan_9', 'pertanyaan_10'], 'pertanyaan_100');
    await lastDimensionButton.click();
    await lastDimensionButton.and(page.locator('[aria-current="true"][aria-expanded="true"]')).waitFor({ state: 'visible' });
    await assertSelection(lastIndicator, 'Dimensi 10', ['pertanyaan_99', 'pertanyaan_100'], 'pertanyaan_10');
    await checkLayout(1, 'mobile-large-instrument');
    await button('Tambah Pertanyaan pada Indikator 3').click();
    await page.getByTestId('builder-node-label').waitFor({ state: 'visible' });
    await page.getByTestId('builder-option-label').first().waitFor({ state: 'hidden' });
    const modalInput = page.getByTestId('builder-node-label');
    const modalBounds = await modalInput.evaluate(element => {
        const rect = element.getBoundingClientRect();
        return { left: rect.left, right: rect.right, width: document.documentElement.clientWidth };
    });
    assert.ok(modalBounds.left >= -2 && modalBounds.right <= modalBounds.width + 2, 'mobile editor input clipped: ' + JSON.stringify(modalBounds));
    await page.screenshot({ path: path.join(screenshots, 'mobile-question-editor.png') });
    await button('Batal').click();
    await page.getByTestId('builder-node-label').waitFor({ state: 'hidden' });
    console.log('PASS 10 dimensions / 30 indicators / 100 questions on desktop and mobile');

    await page.setViewportSize({ width: 1440, height: 1000 });
    await open(fixture.participantUrl);
    const copiedRow = page.getByRole('row').filter({ hasText: 'QA Peserta Salin Template' });
    const manualRow = page.getByRole('row').filter({ hasText: 'QA Peserta Manual' });
    await copiedRow.getByText('Belum diatur', { exact: true }).waitFor();
    await manualRow.getByText('Belum diatur', { exact: true }).waitFor();

    async function selectField(testId, option) {
        const field = page.getByTestId(testId).first();
        await field.waitFor({ state: 'visible' });
        const native = field.locator('select:visible');
        if (await native.count()) {
            await native.selectOption({ label: option });
            return;
        }
        const trigger = field.getByRole('combobox').or(field.locator('.fi-select-input-btn')).first();
        await trigger.click();
        await page.getByText(option, { exact: true }).filter({ visible: true }).last().click();
    }

    const weights = page.getByTestId('participant-category-weight');
    await copiedRow.getByRole('button', { name: 'Atur', exact: true }).click();
    await selectField('participant-template-field', 'QA Template Pembobotan');
    await weights.nth(1).waitFor({ state: 'visible' });
    assert.equal(await weights.nth(0).inputValue(), '60');
    assert.equal(await weights.nth(1).inputValue(), '40');
    await weights.nth(0).fill('70');
    await weights.nth(1).fill('30');
    await page.screenshot({ path: path.join(screenshots, 'participant-template-override.png') });
    await button('Simpan konfigurasi').click();
    await copiedRow.getByText('Khusus peserta', { exact: true }).waitFor();
    await weights.first().waitFor({ state: 'hidden' });

    await manualRow.getByRole('button', { name: 'Atur', exact: true }).click();
    await page.getByTestId('participant-template-field').waitFor({ state: 'visible' });
    if (await weights.count() === 0) {
        await button('Tambah kategori penilai').click();
    }
    await selectField('participant-category-field', 'QA Rekan Kerja');
    await weights.first().fill('100');
    await page.screenshot({ path: path.join(screenshots, 'participant-manual-no-template.png') });
    await button('Simpan konfigurasi').click();
    await manualRow.getByText('Khusus peserta', { exact: true }).waitFor();
    await weights.first().waitFor({ state: 'hidden' });

    await open(fixture.participantUrl);
    await copiedRow.getByRole('button', { name: 'Atur', exact: true }).click();
    await weights.nth(1).waitFor({ state: 'visible' });
    assert.equal(await weights.nth(0).inputValue(), '70');
    assert.equal(await weights.nth(1).inputValue(), '30');
    await button('Batal').click();
    await weights.first().waitFor({ state: 'hidden' });
    await manualRow.getByRole('button', { name: 'Atur', exact: true }).click();
    await weights.first().waitFor({ state: 'visible' });
    assert.equal(await weights.first().inputValue(), '100');
    assert.equal(await weights.count(), 1);
    assert.ok(!(await page.getByTestId('participant-template-field').innerText()).includes('QA Template Pembobotan'));
    await button('Batal').click();
    await weights.first().waitFor({ state: 'hidden' });
    await page.screenshot({ path: path.join(screenshots, 'participant-configuration-table.png'), fullPage: true });
    console.log('PASS participant template copy, editable weights, manual bypass and persistent independent configurations');
    assert.equal(errors.length, 0, 'Browser or HTTP errors: ' + errors.join('; '));
} catch (error) {
    await page.screenshot({ path: path.join(screenshots, 'failure.png'), fullPage: true }).catch(() => {});
    throw error;
} finally {
    await browser.close();
}
