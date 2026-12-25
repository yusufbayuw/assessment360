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

const base = process.env.APP_URL ?? 'http://127.0.0.1:8765';
assert.match(base, /^http:\/\/127\.0\.0\.1:[0-9]+$/, 'Browser QA must use an isolated loopback server');
const button = name => page.getByRole('button', { name, exact: true });
const builder = id => base + '/admin/instrument-versions/builder/' + id;
const layout = page.locator('.assessment-builder-layout');

async function open(url, target = page) {
    const response = await target.goto(url, { waitUntil: 'domcontentloaded' });
    assert.ok(response?.ok(), 'Page failed: ' + url);
    await target.waitForFunction(() => Boolean(window.Livewire && window.Alpine));
}

async function loginAdmin(target, email) {
    await target.locator('input[type=email]').fill(email);
    await target.locator('input[type=password]').fill(process.env.BROWSER_QA_PASSWORD);
    await target.locator('button[type=submit]').click();
    await target.waitForURL(url => url.pathname === '/admin' || url.pathname === '/admin/');
}
// REV-05 samples a representative task per persona at narrow reflow widths.
async function checkReleasePage(target, id) {
    const original = target.viewportSize();
    for (const width of [1440, 720, 320]) {
        await target.setViewportSize({ width, height: width === 320 ? 800 : 1000 });
        await target.waitForFunction(() => document.documentElement.scrollWidth <= innerWidth + 2);
        assert.equal(await target.locator('main').count(), 1, id + ' main landmark');
        assert.equal(await target.locator('html').getAttribute('lang'), 'id', id + ' page language');
    }
    const session = await target.context().newCDPSession(target);
    try {
        const { nodes } = await session.send('Accessibility.getFullAXTree');
        const focusable = nodes.filter(node => !node.ignored &&
            node.properties?.some(property => property.name === 'focusable' && property.value?.value === true) &&
            ['button', 'link', 'textbox', 'combobox', 'checkbox', 'radio', 'slider'].includes(node.role?.value));
        assert.ok(focusable.length > 0, id + ' accessible controls');
        assert.deepEqual(focusable.filter(node => !node.name?.value?.trim()).map(node => node.role.value), [], id + ' unnamed focusable controls');
    } finally {
        await session.detach();
    }
    await target.screenshot({ path: path.join(screenshots, 'rev05-' + id + '-320.png'), animations: 'disabled' });
    await target.setViewportSize(original);
    console.log('PASS REV-05 representative reflow, landmark and accessible names: ' + id);
}

async function checkSkipLink(target) {
    await target.keyboard.press('Tab');
    assert.equal(await target.evaluate(() => document.activeElement.getAttribute('href')), '#portal-content');
    await target.keyboard.press('Enter');
    await target.waitForFunction(() => document.activeElement.id === 'portal-content');
}

async function checkFieldError(field) {
    assert.equal(await field.getAttribute('aria-invalid'), 'true');
    assert.ok((await field.getAttribute('aria-describedby'))?.split(/\s+/).includes('portal-errors'));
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
    await page.getByText('Gunakan email pengguna administrasi.', { exact: true }).waitFor();
    const adminLoginTip = page.locator('svg[x-tooltip*="Email harus terdaftar"]');
    await adminLoginTip.hover();
    await page.getByRole('tooltip').filter({ hasText: 'Email harus terdaftar' }).waitFor();
    await page.screenshot({ path: path.join(screenshots, 'admin-field-tooltip.png'), animations: 'disabled' });
    await loginAdmin(page, 'browser-qa@example.test');
    console.log('PASS authenticated SDM browser session');
    await checkBrandLogo();
    const sidebar = page.locator('.fi-sidebar-nav').first();
    await sidebar.waitFor({ state: 'visible' });
    const sidebarPaths = await sidebar.locator('a[href]').evaluateAll(links => links.map(link => new URL(link.href).pathname));
    const expectedWorkflow = [
        '/admin/organizational-units', '/admin/positions', '/admin/employees', '/admin/reviewer-categories',
        '/admin/instrument-versions', '/admin/scoring-policies', '/admin/assessment-periods',
        '/admin/reviewer-accounts', '/admin/map-reviewers', '/admin/manage-assignments', '/admin/completion-progress',
        '/admin/process-results', '/admin/employee-acknowledgements', '/admin/aggregate-results', '/admin/unit-analytics', '/admin/development-plans',
        '/admin/report-files', '/admin/import-data',
    ];
    const systemPaths = ['/admin/settings', '/admin/role-permissions', '/admin/users', '/admin/document-templates', '/admin/audit-entries'];
    const legacyNavigationPaths = ['/admin/instrument-templates', '/admin/issue-reviewer-accounts'];
    assert.deepEqual(sidebarPaths.filter(item => expectedWorkflow.includes(item) || systemPaths.includes(item) || legacyNavigationPaths.includes(item)), expectedWorkflow);
    await page.screenshot({ path: path.join(screenshots, 'workflow-sidebar-sdm.png') });
    console.log('PASS actual SDM sidebar workflow order and restricted system menu absence');
    const clippedLabels = await sidebar.locator('.fi-sidebar-item-label').evaluateAll(labels => labels
        .filter(label => label.getClientRects().length && label.scrollWidth > label.clientWidth + 2)
        .map(label => label.textContent.trim()));
    assert.deepEqual(clippedLabels, [], 'Sidebar labels must not be horizontally clipped');

    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
        for (const [route, name] of [
            ['/admin/map-reviewers', 'mapping'],
            ['/admin/report-files', 'report-export'],
            ['/admin/import-data', 'import'],
        ]) {
            await open(base + route);
            const form = page.locator('form.assessment-admin-form').first();
            const submit = form.locator('button[type=submit]');
            await submit.waitFor({ state: 'visible' });
            const metrics = await submit.evaluate(button => {
                const previous = button.previousElementSibling;
                return { gap: button.getBoundingClientRect().top - previous.getBoundingClientRect().bottom,
                    height: button.getBoundingClientRect().height };
            });
            assert.ok(metrics.gap >= 16, name + ' form/action spacing: ' + JSON.stringify(metrics));
            assert.ok(metrics.height >= (width === 390 ? 44 : 40), name + ' action height');
            await page.screenshot({ path: path.join(screenshots, 'spacing-' + name + '-' + width + '.png') });
        }
        await open(base + '/admin/issue-reviewer-accounts');
        const picker = page.getByText('Periode Penilaian', { exact: true }).filter({ visible: true }).first();
        await picker.waitFor({ state: 'visible' });
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), 'Issuance form overflow');
        await page.screenshot({ path: path.join(screenshots, 'spacing-issuance-' + width + '.png') });
        if (width === 390) {
            for (const route of ['/admin/employees', '/admin/assessment-periods', '/admin/reviewer-accounts']) {
                await open(base + route);
                const table = page.locator('table.fi-ta-table-stacked-on-mobile').first();
                await table.waitFor({ state: 'visible' });
                assert.equal(await table.evaluate(element => getComputedStyle(element).display), 'block');
                assert.ok(await table.evaluate(element => element.scrollWidth <= element.clientWidth + 2), 'Stacked table overflow: ' + route);
            }
        }
    }
    await page.setViewportSize({ width: 1440, height: 1000 });
    console.log('PASS global native theme spacing, unclipped sidebar and mobile stacked tables');

    // All credentials produced here are disposable synthetic fixtures.
    // Never capture the downloaded credential contents in screenshots or logs.
    await open(base + '/admin/issue-reviewer-accounts');
    const issueForm = page.locator('form').filter({ has: page.locator('select[id="form.type"]') });
    await issueForm.locator('select[id="form.type"]').selectOption('internal');
    const employeeLabel = issueForm.locator('.fi-fo-field-label-content').filter({ hasText: 'Pegawai Penerima (untuk internal)' });
    await employeeLabel.waitFor({ state: 'visible' });
    await issueForm.locator('select[id="form.type"]').selectOption('external_named');
    await page.locator('[id="form.recipient_name"]').waitFor();
    await employeeLabel.waitFor({ state: 'hidden' });
    await issueForm.locator('select[id="form.type"]').selectOption('external_unidentified');
    await issueForm.locator('[id="form.quantity"]').waitFor();
    const issueTip = issueForm.locator('svg[x-tooltip*="Penerima internal atau eksternal bernama selalu satu akun"]');
    await issueTip.hover();
    await page.getByRole('tooltip').filter({ hasText: 'maksimal 1.000 penugasan' }).waitFor();
    await issueForm.locator('[id="form.quantity"]').fill('2');
    await issueForm.locator('select[id="form.format"]').selectOption('xlsx');
    const [issuedFile, issuedPost] = await Promise.all([
        page.waitForEvent('download'),
        page.waitForRequest(req => req.method() === 'POST' && new URL(req.url()).pathname === '/admin/dokumen-penilai/terbitkan'),
        issueForm.locator('button[type=submit]').click(),
    ]);
    assert.equal(new URLSearchParams(issuedPost.postData()).get('quantity'), '2');
    assert.equal(new URLSearchParams(issuedPost.postData()).get('format'), 'xlsx');
    assert.equal(issuedFile.suggestedFilename(), 'surat-penugasan-rahasia.xlsx');
    assert.equal(await issuedFile.failure(), null);
    await issuedFile.delete();

    await open(base + '/admin/reviewer-accounts');
    const accountRows = page.locator('table tbody tr').filter({ has: page.locator('input[type=checkbox]') });
    assert.ok(await accountRows.count() >= 3);
    const newest = accountRows.nth(0);
    const next = accountRows.nth(1);
    assert.ok(!(await newest.innerText()).includes(fixture.portalAccount.username));
    assert.ok(!(await next.innerText()).includes(fixture.portalAccount.username));
    await newest.locator('input[type=checkbox]').first().check();
    await next.locator('input[type=checkbox]').first().check();
    await page.getByRole('button', { name: 'Aksi Massal' }).click();
    await page.getByText('Reset Kata Sandi Massal', { exact: true }).click();
    await page.waitForURL(url => url.pathname === '/admin/issue-reviewer-accounts' && url.searchParams.get('operation') === 'reset');
    const batch = page.locator('.assessment-admin-form').filter({ has: page.locator('[id="confirmationForm.confirmed"]') });
    await batch.waitFor();
    await batch.getByText(/2 akun dipilih/).waitFor();
    assert.ok(!(await batch.innerText()).includes(fixture.portalAccount.username));
    await page.screenshot({ path: path.join(screenshots, 'credential-batch-confirmation.png') });
    await batch.locator('select[id="confirmationForm.format"]').selectOption('xlsx');
    await batch.locator('input[id="confirmationForm.confirmed"]').check();
    const [resetFile] = await Promise.all([
        page.waitForEvent('download'),
        batch.getByRole('button', { name: 'Reset dan Unduh' }).click(),
    ]);
    assert.equal(resetFile.suggestedFilename(), 'kredensial-penilai-baru.xlsx');
    assert.equal(await resetFile.failure(), null);
    await resetFile.delete();

    await open(base + '/admin/reviewer-accounts');
    await accountRows.nth(0).locator('input[type=checkbox]').first().check();
    await accountRows.nth(1).locator('input[type=checkbox]').first().check();
    await page.getByRole('button', { name: 'Aksi Massal' }).click();
    await page.getByText('Cetak Ulang Surat Massal', { exact: true }).click();
    await page.waitForURL(url => url.pathname === '/admin/issue-reviewer-accounts' && url.searchParams.get('operation') === 'print');
    await page.screenshot({ path: path.join(screenshots, 'credential-batch-print.png') });
    await page.locator('input[id="confirmationForm.confirmed"]').check();
    const [printFile] = await Promise.all([
        page.waitForEvent('download'),
        page.getByRole('button', { name: 'Unduh Surat PDF' }).click(),
    ]);
    assert.equal(printFile.suggestedFilename(), 'surat-penugasan-cetak-ulang-massal.pdf');
    assert.equal(await printFile.failure(), null);
    await printFile.delete();
    const [reprintExcel] = await Promise.all([
        page.waitForEvent('download'),
        page.getByRole('button', { name: 'Unduh Excel Rahasia', exact: true }).click(),
    ]);
    assert.equal(reprintExcel.suggestedFilename(), 'kredensial-penilai-cetak-ulang.xlsx');
    assert.equal(await reprintExcel.failure(), null);
    await reprintExcel.delete();
    const [lettersZip] = await Promise.all([
        page.waitForEvent('download'),
        page.getByRole('button', { name: 'Unduh Surat Individual ZIP', exact: true }).click(),
    ]);
    assert.equal(lettersZip.suggestedFilename(), 'surat-penugasan-individual.zip');
    assert.ok((await readFile(await lettersZip.path())).subarray(0, 4).equals(Buffer.from([0x50, 0x4b, 0x03, 0x04])));
    await lettersZip.delete();
    console.log('PASS confidential individual PDF ZIP download');

    await open(base + '/admin/reviewer-accounts');
    await accountRows.first().getByRole('link', { name: 'Kredensial', exact: true }).click();
    await page.waitForURL(url => url.pathname === '/admin/issue-reviewer-accounts' && url.searchParams.get('operation') === 'print');
    await page.locator('input[id="confirmationForm.confirmed"]').check();
    await page.getByRole('button', { name: 'Lihat / Salin Kredensial', exact: true }).click();
    await page.waitForURL(url => url.pathname === '/admin/dokumen-penilai/massal');
    await page.locator('#secret[type=password]').waitFor({ state: 'visible' });
    await page.getByRole('button', { name: 'Tampilkan kata sandi', exact: true }).click();
    await page.locator('#secret[type=text]').waitFor({ state: 'visible' });
    await page.getByRole('button', { name: 'Sembunyikan kata sandi', exact: true }).click();
    await page.locator('#secret[type=password]').waitFor({ state: 'visible' });
    await page.setViewportSize({ width: 390, height: 844 });
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), 'Credential access page mobile overflow');
    // Do not capture credential values in screenshot artifacts.
    await page.getByRole('link', { name: 'Kembali ke unduhan rahasia', exact: true }).click();
    await page.waitForURL(url => url.pathname === '/admin/issue-reviewer-accounts');
    await page.setViewportSize({ width: 1440, height: 1000 });
    await open(base + '/admin/manage-assignments');
    await page.getByText('Daftar Penugasan', { exact: true }).waitFor({ state: 'visible' });
    await page.screenshot({ path: path.join(screenshots, 'manage-assignments-desktop.png') });
    console.log('PASS confirmed credential view mask toggle, Excel reprint and assignment management page');

    await open(base + '/admin/reviewer-accounts');
    await page.getByRole('link', { name: 'Ekspor Daftar Penilai' }).click();
    await page.waitForURL(url => url.pathname === '/admin/report-files' && url.searchParams.get('type') === 'reviewer_accounts');
    await page.getByText('Daftar Akun Penilai (Tanpa Kata Sandi)', { exact: true }).filter({ visible: true }).first().waitFor();
    await page.screenshot({ path: path.join(screenshots, 'reviewer-roster-export.png') });
    console.log('PASS credential issuance XLSX, confirmed batch rotation, PDF reprint and roster export navigation');



    await open(base + '/admin?period=' + fixture.portalPeriod);
    await page.getByText('Ruang Kerja SDM', { exact: true }).waitFor();
    await page.getByText('Periksa kekurangan penilai', { exact: true }).waitFor();
    await page.screenshot({ path: path.join(screenshots, 'role-workspace-sdm.png') });
    await page.setViewportSize({ width: 390, height: 844 });
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), 'Workspace mobile overflow');
    await page.screenshot({ path: path.join(screenshots, 'role-workspace-sdm-mobile.png') });
    await page.setViewportSize({ width: 1440, height: 1000 });
    await open(base + '/admin/bulk-issue-reviewers?period=' + fixture.portalPeriod);
    await button('Pratinjau Penerima').click();
    const bulkForm = page.locator('form').filter({ has: page.locator('[id="confirmationForm.confirmed"]') });
    await bulkForm.waitFor();
    await page.getByText(/1 akun baru/).first().waitFor();
    await page.screenshot({ path: path.join(screenshots, 'bulk-internal-preview.png') });
    await bulkForm.locator('select[id="confirmationForm.format"]').selectOption('xlsx');
    await bulkForm.locator('input[id="confirmationForm.confirmed"]').check();
    const [bulkFile] = await Promise.all([
        page.waitForEvent('download'),
        bulkForm.getByRole('button', { name: 'Terbitkan dan Unduh', exact: true }).click(),
    ]);
    assert.equal(bulkFile.suggestedFilename(), 'kredensial-internal-massal.xlsx');
    assert.equal(await bulkFile.failure(), null);
    await bulkFile.delete();
    await button('Pratinjau Penerima').click();
    await page.getByText('Tidak ada akun baru yang perlu diterbitkan pada pilihan ini.', { exact: true }).waitFor();
    await open(base + '/admin/assessment-readiness?period=' + fixture.portalPeriod);
    await page.getByText('Kurang penugasan aktif', { exact: true }).filter({ visible: true }).first().waitFor();
    await page.screenshot({ path: path.join(screenshots, 'assignment-readiness-desktop.png') });
    await page.setViewportSize({ width: 390, height: 844 });
    await page.screenshot({ path: path.join(screenshots, 'assignment-readiness-mobile.png') });
    await page.setViewportSize({ width: 1440, height: 1000 });
    await open(base + '/admin/completion-progress?period=' + fixture.portalPeriod);
    await page.getByRole('link', { name: 'Daftar Penilai Belum Selesai', exact: true }).click();
    await page.waitForURL(url => url.pathname === '/admin/reviewer-accounts' && url.searchParams.get('filters[completion][value]') === 'incomplete');
    await page.getByRole('row').filter({ hasText: fixture.portalAccount.username }).getByText('1 belum selesai', { exact: true }).waitFor();
    assert.equal(await page.locator('table tbody tr').filter({ has: page.locator('input[type=checkbox]') }).count(), 1);
    await page.screenshot({ path: path.join(screenshots, 'reviewer-follow-up.png'), animations: 'disabled' });
    console.log('PASS role workspace, internal bulk issuance preview/repeat, readiness and scoped follow-up');

    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
        await open(base + '/admin/process-results');
        await page.getByRole('row').filter({ hasText: 'QA Tinjau Publikasi' }).getByRole('button', { name: 'Setujui Publikasi', exact: true }).click();
        await page.locator('.fi-callout-heading').filter({ hasText: 'Ada hasil tanpa skor valid' }).waitFor({ state: 'visible' });
        await page.getByText('hasil pegawai telah difinalisasi', { exact: false }).filter({ visible: true }).first().waitFor();
        await page.getByRole('button', { name: 'Publikasikan', exact: true }).waitFor();
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), 'Publication review mobile overflow');
        await page.screenshot({ path: path.join(screenshots, 'publication-summary-' + width + '.png') });
    }
    await page.setViewportSize({ width: 1440, height: 1000 });
    console.log('PASS publication summary with missing scores on desktop and mobile');

    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
        await open(base + '/admin/process-results');
        await page.getByRole('row').filter({ hasText: 'QA Maker Checker' }).getByRole('button', { name: 'Tinjau Publikasi', exact: true }).click();
        await page.locator('.fi-callout-heading').filter({ hasText: 'Menunggu pemeriksa lain' }).waitFor({ state: 'visible' });
        assert.ok(await page.getByRole('button', { name: 'Publikasikan', exact: true }).isDisabled());
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), 'Maker review overflow');
        await page.screenshot({ path: path.join(screenshots, 'publication-maker-' + width + '.png'), animations: 'disabled' });
    }
    const checkerPage = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    checkerPage.on('pageerror', error => errors.push(error.message));
    checkerPage.on('response', response => {
        if (response.status() >= 500) errors.push('HTTP ' + response.status() + ' ' + new URL(response.url()).pathname);
    });
    try {
        await open(base + '/admin/login', checkerPage);
        await loginAdmin(checkerPage, 'browser-qa-super_admin@example.test');
        for (const width of [1440, 390]) {
            await checkerPage.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
            await open(base + '/admin/process-results', checkerPage);
            await checkerPage.getByRole('row').filter({ hasText: 'QA Maker Checker' }).getByRole('button', { name: 'Setujui Publikasi', exact: true }).click();
            await checkerPage.getByText('Maker-checker (dua pengguna)', { exact: true }).filter({ visible: true }).last().waitFor();
            const submit = checkerPage.getByRole('button', { name: 'Publikasikan', exact: true });
            await submit.waitFor();
            assert.ok(await submit.isEnabled());
            assert.ok(await checkerPage.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), 'Checker review overflow');
            await checkerPage.screenshot({ path: path.join(screenshots, 'publication-checker-' + width + '.png'), animations: 'disabled' });
            if (width === 390) {
                await submit.click();
                await checkerPage.getByRole('row').filter({ hasText: 'QA Maker Checker' }).getByText('Dipublikasikan', { exact: true }).waitFor();
            }
        }
    } finally {
        await checkerPage.close();
    }
    console.log('PASS maker blocked and distinct checker publishes on desktop/mobile');

    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
        await open(base + '/admin/assessment-periods');
        const draft = page.getByRole('row').filter({ hasText: 'QA Ambang Peserta' });
        await draft.getByRole('button', { name: 'Aksi lainnya', exact: true }).click();
        await page.getByText('Ubah', { exact: true }).filter({ visible: true }).last().click();
        const modal = page.locator('.fi-modal-window:visible').last();
        const section = modal.getByText('Interpretasi Hasil (opsional)', { exact: true });
        await section.click();
        const target = modal.locator('input[id$=".result_interpretation_policy.target"]');
        const unitMinimum = modal.locator('input[id$=".result_interpretation_policy.unit_minimum"]');
        await target.waitFor({ state: 'visible' });
        assert.equal(await target.inputValue(), width === 1440 ? '75' : '72.5');
        assert.equal(await unitMinimum.inputValue(), '4');
        const bandLabels = modal.locator('input[id*=".result_interpretation_policy.bands."][id$=".label"]');
        await bandLabels.last().waitFor({ state: 'visible' });
        assert.deepEqual(await bandLabels.evaluateAll(inputs => inputs.map(input => input.value)), ['Perlu Pengembangan QA', 'Memadai QA']);
        await section.scrollIntoViewIfNeeded();
        assert.ok(await modal.evaluate(element => element.scrollWidth <= innerWidth + 2), 'Interpretation policy form overflow');
        await page.screenshot({ path: path.join(screenshots, 'dyn04-policy-form-' + width + '.png'), animations: 'disabled' });
        if (width === 1440) {
            await target.fill('72.5');
            await modal.getByRole('button', { name: 'Simpan', exact: true }).click();
            await modal.waitFor({ state: 'hidden' });
        }
    }
    console.log('PASS native interpretation policy form edit and reload on desktop/mobile');

    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
        await open(fixture.reportUrl);
        await page.getByText('Ringkasan Hasil Individu', { exact: true }).waitFor();
        await page.getByText('Predikat berdasarkan kebijakan periode', { exact: true }).waitFor();
        await page.getByText('Memadai QA', { exact: true }).waitFor();
        await page.getByText('80,00 / 100 · Belum mencapai target', { exact: true }).waitFor();
        await page.getByText('Dimensi tertinggi', { exact: true }).waitFor();
        await page.getByText('Dimensi terendah', { exact: true }).waitFor();
        const aggregateScore = page.locator('.fi-wi-stats-overview-stat-value').filter({ hasText: '77,50 / 100' });
        await aggregateScore.waitFor({ state: 'visible' });
        assert.equal((await aggregateScore.innerText()).trim(), '77,50 / 100');
        await page.getByText('Profil Dimensi', { exact: true }).waitFor();
        await page.getByText('Hasil per Kategori', { exact: true }).waitFor();
        await page.waitForFunction(() => {
            const element = document.querySelector('[data-chart-type="radar"]');
            const chart = element && window.Alpine?.$data(element)?.getChart?.();
            return chart && chart.scales.x?.options.display === false && chart.scales.y?.options.display === false
                && chart.scales.r?.min === 0 && chart.scales.r?.max === 100;
        });
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), 'Individual report overflow');
        await page.screenshot({ path: path.join(screenshots, 'individual-summary-' + width + '.png'), animations: 'disabled' });
        await open(base + '/admin/unit-analytics?period=' + fixture.reportPeriod);
        await page.getByText('Ringkasan Periode', { exact: true }).waitFor();
        await page.getByText('1 dari 2 (50,0%)', { exact: true }).waitFor();
        await page.getByText('Minimum 5 peserta per unit; seluruh skor harus tersedia dan sebanding.', { exact: true }).waitFor();
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), 'Period report overflow');
        await page.screenshot({ path: path.join(screenshots, 'period-summary-' + width + '.png'), animations: 'disabled' });
    }
    await page.setViewportSize({ width: 1440, height: 1000 });
    await open(fixture.reportUrl);
    await page.getByRole('link', { name: 'Ekspor Laporan', exact: true }).click();
    await page.waitForURL(url => url.pathname === '/admin/report-files' && url.searchParams.get('type') === 'individual' && url.searchParams.get('format') === 'pdf');
    await button('Buat Ekspor').click();
    const reportRow = page.getByRole('row').filter({ hasText: 'Hasil Agregat Individu' });
    await reportRow.getByText('Siap', { exact: true }).waitFor();
    const [reportFile] = await Promise.all([
        page.waitForEvent('download'),
        reportRow.getByRole('link', { name: 'Unduh', exact: true }).click(),
    ]);
    assert.equal(reportFile.suggestedFilename(), 'assessment360-individual.pdf');
    assert.ok((await readFile(await reportFile.path())).subarray(0, 5).equals(Buffer.from('%PDF-')));
    await reportFile.delete();
    console.log('PASS individual and period interpretation, contextual PDF download, desktop and mobile');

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
    const previewRadio = page.locator('.assessment-builder-preview input[type=radio]').first();
    assert.ok(await previewRadio.isEnabled());
    await previewRadio.check();
    assert.ok(await previewRadio.isChecked());
    await button('Reset simulasi').click();
    assert.ok(!(await previewRadio.isChecked()));
    await button('Tutup Pratinjau').click();
    await button('Tutup Pratinjau').waitFor({ state: 'hidden' });
    await checkLayout(2, 'desktop-editor');
    console.log('PASS contextual creation, default Likert, saved draft reload and isolated interactive preview');

    for (const [type, title] of [
        ['Nilai Numerik', 'QA Numerik'],
        ['Pilihan Tunggal', 'QA Tunggal'],
        ['Pilihan Majemuk', 'QA Majemuk'],
        ['Teks Pendek', 'QA Singkat'],
        ['Teks Panjang', 'QA Panjang'],
        ['Ya/Tidak', 'QA Biner'],
    ]) {
        await button('Tambah Pertanyaan pada QA Kejujuran').click();
        const label = page.getByTestId('builder-node-label');
        await label.waitFor({ state: 'visible' });
        await label.fill(title);
        await selectField('builder-answer-type', type);
        if (type === 'Nilai Numerik') {
            const step = page.getByTestId('builder-number-step');
            await step.waitFor({ state: 'visible' });
            assert.equal(await page.getByTestId('builder-number-min').inputValue(), '0');
            assert.equal(await page.getByTestId('builder-number-max').inputValue(), '100');
            await step.fill('5');
            await page.getByTestId('builder-number-min-label').fill('Rendah');
            await page.getByTestId('builder-number-max-label').fill('Tinggi');
            await page.screenshot({ path: path.join(screenshots, 'numeric-editor.png') });
        } else if (type === 'Pilihan Tunggal' || type === 'Pilihan Majemuk') {
            const options = page.getByTestId('builder-option-label').filter({ visible: true });
            await options.nth(1).waitFor({ state: 'visible' });
            assert.equal(await options.count(), 2);
            await options.nth(0).fill('Rendah');
            await options.nth(1).fill('Tinggi');
            const scores = page.getByTestId('builder-option-score').filter({ visible: true });
            await scores.nth(0).fill('0');
            await scores.nth(1).fill('4');
        } else if (type === 'Ya/Tidak') {
            const options = page.getByTestId('builder-option-label').filter({ visible: true });
            await options.nth(1).waitFor({ state: 'visible' });
            assert.equal(await options.count(), 2);
            assert.equal(await options.nth(0).inputValue(), 'Tidak');
            assert.equal(await options.nth(1).inputValue(), 'Ya');
            assert.equal(await button('Tambah opsi jawaban').filter({ visible: true }).count(), 0);
        } else {
            await page.getByText(/Pertanyaan kualitatif tidak memengaruhi skor/).waitFor({ state: 'visible' });
            assert.equal(await page.getByTestId('builder-option-label').filter({ visible: true }).count(), 0);
        }
        await button('Simpan').click();
        await label.waitFor({ state: 'hidden' });
        const code = title.toLowerCase().replaceAll(' ', '_');
        const card = page.getByTestId('builder-question-' + code);
        await card.waitFor({ state: 'visible' });
        assert.ok((await card.innerText()).includes(title));
        assert.ok((await card.innerText()).includes(type));
        console.log('PASS editor persisted ' + type + ' as ' + code);
    }
    await open(builder(fixture.empty));
    await page.locator('.assessment-builder-nav').filter({ hasText: 'QA Kejujuran' }).click();
    await button('Pratinjau').click();
    const preview = page.locator('[data-question-preview]');
    for (const type of ['likert', 'numeric', 'single_choice', 'multiple_choice', 'short_text', 'long_text', 'yes_no']) {
        await preview.locator('[data-question-type="' + type + '"]').waitFor({ state: 'visible' });
    }
    const previewNumber = preview.locator('[data-number-input]');
    const previewSlider = preview.locator('[data-number-slider]');
    assert.equal(await previewNumber.inputValue(), '');
    assert.equal(await previewSlider.getAttribute('step'), '5');
    assert.equal(await previewSlider.getAttribute('name'), null);
    await previewSlider.focus();
    await previewSlider.press('Home');
    assert.equal(await previewNumber.inputValue(), '0');
    await previewNumber.fill('101');
    await preview.locator('[data-number-error]').waitFor({ state: 'visible' });
    await previewNumber.fill('72.5');
    await preview.locator('[data-number-error]').waitFor({ state: 'hidden' });
    assert.ok(Math.abs(Number(await previewSlider.inputValue()) - 72.5) <= 2.5);
    const multiple = preview.locator('[data-question-type="multiple_choice"]');
    await multiple.locator('input[type=checkbox]').nth(0).check();
    await multiple.locator('input[type=checkbox]').nth(1).check();
    assert.equal(await multiple.locator('[data-choice-count]').innerText(), '2 pilihan dipilih');
    const text = preview.locator('[data-question-type="short_text"]');
    await text.locator('[data-text-answer]').fill('QA');
    assert.equal(await text.locator('[data-text-count]').innerText(), '2/255 karakter');
    await button('Reset simulasi').click();
    assert.equal(await previewNumber.inputValue(), '');
    assert.equal(await text.locator('[data-text-answer]').inputValue(), '');
    assert.equal(await multiple.locator('[data-choice-count]').innerText(), '0 pilihan dipilih');
    await page.screenshot({ path: path.join(screenshots, 'all-types-preview-desktop.png'), fullPage: true });
    await page.setViewportSize({ width: 390, height: 844 });
    assert.ok(await preview.evaluate(element => {
        const rect = element.getBoundingClientRect();
        return rect.left >= -2 && rect.right <= innerWidth + 2 && element.scrollWidth <= element.clientWidth + 2;
    }));
    await page.screenshot({ path: path.join(screenshots, 'all-types-preview-mobile.png'), fullPage: true });
    await page.setViewportSize({ width: 1440, height: 1000 });
    console.log('PASS native editor creates all seven types; responsive interactive preview, slider and manual validation, counters and reset');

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
    await firstIndicator.scrollIntoViewIfNeeded();
    await page.screenshot({ path: path.join(screenshots, 'rev03-after-selection-1440.png'), animations: 'disabled' });
    await workspace.scrollIntoViewIfNeeded();
    await page.screenshot({ path: path.join(screenshots, 'rev03-after-editor-1440.png'), animations: 'disabled' });
    await page.screenshot({ path: path.join(screenshots, 'rev03-after-full-1440.png'), fullPage: true, animations: 'disabled' });
    await lastDimensionButton.click();
    await lastDimensionButton.and(page.locator('[aria-current="true"][aria-expanded="true"]')).waitFor({ state: 'visible' });
    await assertSelection(lastIndicator, 'Dimensi 10', ['pertanyaan_99', 'pertanyaan_100'], 'pertanyaan_10');
    await checkLayout(2, 'desktop-large-instrument');
    await button('Ke editor indikator').waitFor({ state: 'hidden' });
    await button('Kembali ke struktur').waitFor({ state: 'hidden' });

    async function assertNavigationFocus(target) {
        await target.waitFor({ state: 'visible' });
        assert.ok(await target.evaluate(element => {
            const rect = element.getBoundingClientRect();
            const topbar = document.querySelector('.fi-topbar')?.getBoundingClientRect();
            return document.activeElement === element
                && rect.top >= Math.max(0, topbar?.bottom ?? 0) - 2
                && rect.top + Math.min(rect.height, 44) <= innerHeight;
        }), 'Navigation must focus a target visible below the topbar');
    }

    // REV-03: keep the same tree and editor, with a direct round trip on
    // narrow stacked layouts. No navigation request may change the draft.
    for (const width of [320, 390]) {
        await page.setViewportSize({ width, height: 844 });
        await open(builder(fixture.large));
        await assertSelection(firstIndicator, 'Dimensi 1', ['pertanyaan_9', 'pertanyaan_10'], 'pertanyaan_100');
        const revision = page.getByText(/^Draf tersimpan · Revisi /);
        const initialRevision = await revision.innerText();
        const toEditor = button('Ke editor indikator');
        const toStructure = button('Kembali ke struktur');
        await firstIndicator.scrollIntoViewIfNeeded();
        await toEditor.waitFor({ state: 'visible' });
        assert.equal(await toEditor.count(), 1, 'One shortcut for the selected node');
        assert.ok(await toEditor.evaluate(element => element.getBoundingClientRect().height >= 44), 'Mobile editor shortcut target size');
        await page.screenshot({ path: path.join(screenshots, 'rev03-after-selection-' + width + '.png'), animations: 'disabled' });
        await firstIndicator.focus();
        await page.keyboard.press('Tab');
        await assertNavigationFocus(toEditor);
        await page.keyboard.press('Enter');
        await assertNavigationFocus(workspace);
        await page.screenshot({ path: path.join(screenshots, 'rev03-after-editor-' + width + '.png'), animations: 'disabled' });
        await page.keyboard.press('Tab');
        await assertNavigationFocus(toStructure);
        await page.keyboard.press('Enter');
        await assertNavigationFocus(firstIndicator);
        assert.equal(await firstIndicator.getAttribute('aria-current'), 'true');
        assert.equal(await revision.innerText(), initialRevision);
        await page.screenshot({ path: path.join(screenshots, 'rev03-after-full-' + width + '.png'), fullPage: true, animations: 'disabled' });
        await lastDimensionButton.click();
        await lastDimensionButton.and(page.locator('[aria-current="true"][aria-expanded="true"]')).waitFor();
        await button('Ke editor dimensi').click();
        await assertNavigationFocus(workspace);
        await toStructure.click();
        await assertNavigationFocus(lastDimensionButton);
        await assertSelection(lastIndicator, 'Dimensi 10', ['pertanyaan_99', 'pertanyaan_100'], 'pertanyaan_10');
        await toEditor.click();
        await assertNavigationFocus(workspace);
        await toStructure.click();
        await assertNavigationFocus(lastIndicator);
        assert.equal(await lastIndicator.getAttribute('aria-current'), 'true');
        assert.equal(await revision.innerText(), initialRevision);

        // When the selected indicator's parent is manually collapsed, the
        // shortcut returns to its still-visible parent without changing selection.
        const toggle = lastDimension.getByRole('button', { name: 'Buka atau tutup Dimensi 10' });
        await toggle.click();
        await lastIndicator.waitFor({ state: 'hidden' });
        await toEditor.click();
        await assertNavigationFocus(workspace);
        await toStructure.click();
        await assertNavigationFocus(lastDimensionButton);
        await toggle.click();
        await lastIndicator.and(page.locator('[aria-current="true"]')).waitFor();
        assert.equal(await revision.innerText(), initialRevision);
        await checkLayout(1, 'rev03-last-indicator-' + width);
    }
    await page.emulateMedia({ colorScheme: 'dark' });
    await open(builder(fixture.large));
    await page.waitForFunction(() => document.documentElement.classList.contains('dark'));
    await assertSelection(firstIndicator, 'Dimensi 1', ['pertanyaan_9', 'pertanyaan_10'], 'pertanyaan_100');
    await button('Ke editor indikator').click();
    await assertNavigationFocus(workspace);
    await page.screenshot({ path: path.join(screenshots, 'rev03-after-editor-dark-390.png'), animations: 'disabled' });
    await button('Kembali ke struktur').click();
    await assertNavigationFocus(firstIndicator);
    await page.emulateMedia({ colorScheme: 'light' });
    console.log('PASS REV-03 mobile builder round trip, keyboard focus, collapsed parent, draft revision, dark mode, 320/390/1440px');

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
    await page.locator('.fi-callout-heading').filter({ hasText: 'Perbaiki konfigurasi terlebih dahulu' }).waitFor();
    await page.screenshot({ path: path.join(screenshots, 'configuration-readiness-blocked.png'), animations: 'disabled' });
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
    // Copied pre-DYN-01 templates must hydrate Manual, not an empty required select.
    const relationshipFields = page.locator('.fi-modal-window:visible select[id$=".relationship_policy.type"]');
    assert.equal(await relationshipFields.nth(0).inputValue(), 'manual');
    assert.equal(await relationshipFields.nth(1).inputValue(), 'manual');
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
    await page.waitForFunction(() => document.querySelector('.fi-modal-open [data-testid="participant-category-weight"]')?.value === '0');
    await weights.first().fill('100');
    await page.screenshot({ path: path.join(screenshots, 'participant-manual-no-template.png') });
    await button('Simpan konfigurasi').click();
    await manualRow.getByText('Khusus peserta', { exact: true }).waitFor();
    await weights.first().waitFor({ state: 'hidden' });

    await open(fixture.participantUrl);
    await page.locator('.fi-callout-heading').filter({ hasText: 'Konfigurasi siap dijadwalkan' }).waitFor();
    await page.screenshot({ path: path.join(screenshots, 'configuration-readiness-ready.png'), animations: 'disabled' });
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
    const reviewer = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    reviewer.setDefaultTimeout(25000);
    reviewer.on('pageerror', error => errors.push(error.message));
    reviewer.on('response', response => {
        if (response.status() >= 500) errors.push('HTTP ' + response.status() + ' ' + new URL(response.url()).pathname);
    });
    try {
        const loginPage = await reviewer.goto(base + '/', { waitUntil: 'networkidle' });
        assert.equal(await loginPage.headerValue('referrer-policy'), 'no-referrer');
        await reviewer.locator('.portal-brand img').evaluate(image => image.decode());
        await checkSkipLink(reviewer);
        await checkReleasePage(reviewer, 'reviewer-login');
        const username = reviewer.locator('#username');
        const password = reviewer.locator('#password');
        const loginButton = reviewer.getByRole('button', { name: 'Masuk', exact: true });
        const validation = reviewer.locator('.portal-error');

        async function submitReviewerLogin(name, secret) {
            await username.fill(name);
            await password.fill(secret);
            const [posted] = await Promise.all([
                reviewer.waitForResponse(response => response.url() === base + '/masuk' && response.request().method() === 'POST'),
                loginButton.click(),
            ]);
            assert.equal(posted.status(), 302);
            assert.equal(new URL(await posted.headerValue('location'), base).pathname, '/');
            assert.equal(await posted.request().headerValue('referer'), null);
        }

        await submitReviewerLogin(fixture.portalAccount.username, 'Sandi sintetis salah');
        await validation.filter({ hasText: 'Nama pengguna atau kata sandi tidak dapat digunakan.' }).waitFor();
        assert.equal(await username.inputValue(), '');
        assert.equal(await password.inputValue(), '');
        await submitReviewerLogin('format-salah', 'Sandi sintetis salah');
        await reviewer.locator('#username[aria-invalid=true]').waitFor();
        await validation.waitFor();
        await checkFieldError(username);
        assert.equal(await username.inputValue(), '');
        assert.equal(await password.inputValue(), '');
        await submitReviewerLogin(fixture.portalAccount.username, fixture.portalAccount.password);
        await reviewer.getByRole('link', { name: 'Mulai Penugasan Berikutnya', exact: true }).waitFor();
        await checkReleasePage(reviewer, 'reviewer-dashboard');
        for (const width of [1440, 390]) {
            await reviewer.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
            for (const selector of ['.portal-next', '.assignment-filter']) {
                const card = reviewer.locator(selector);
                assert.ok(await card.evaluate(element => parseFloat(getComputedStyle(element).paddingLeft) >= 12), 'Dashboard card content needs padding: ' + selector);
            }
            assert.ok(await reviewer.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), 'Reviewer dashboard overflow');
            await reviewer.screenshot({ path: path.join(screenshots, 'reviewer-dashboard-' + width + '.png'), animations: 'disabled' });
        }
        await reviewer.setViewportSize({ width: 1440, height: 1000 });
        await reviewer.locator('#assignment-search').fill('not-a-real-target');
        await reviewer.getByRole('button', { name: 'Terapkan Filter', exact: true }).click();
        await reviewer.getByText('Tidak ada penugasan yang sesuai dengan filter.', { exact: true }).waitFor();
        await reviewer.getByRole('link', { name: 'Hapus Filter', exact: true }).click();
        assert.equal(await reviewer.locator('#assignment-search').inputValue(), '');
        await reviewer.getByRole('link', { name: 'Mulai Penilaian', exact: true }).click();
        const form = reviewer.locator('[data-autosave]');
        await form.waitFor({ state: 'visible' });
        await reviewer.waitForLoadState('networkidle');
        const numericGuidance = form.locator('[data-question-type="numeric"] .assessment-field-detail').first();
        await reviewer.setViewportSize({ width: 320, height: 800 });
        await numericGuidance.locator('summary').focus();
        await numericGuidance.locator('summary').press('Enter');
        await numericGuidance.locator('.assessment-field-detail-text').waitFor();
        assert.match(await numericGuidance.locator('.assessment-field-detail-text').innerText(), /Desimal diperbolehkan/);
        assert.ok(await reviewer.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), 'Field help overflows small viewport');
        await reviewer.screenshot({ path: path.join(screenshots, 'reviewer-field-guidance-320.png'), animations: 'disabled' });
        await numericGuidance.locator('summary').press('Enter');
        await reviewer.setViewportSize({ width: 1440, height: 1000 });
        console.log('PASS contextual field guidance, native tooltip and keyboard/mobile detail');
        const numeric = form.locator('[data-number-input]');
        const slider = form.locator('[data-number-slider]');
        const na = form.locator('[data-question-type="numeric"] [data-not-applicable]');
        const progress = form.locator('[data-answered]');
        const status = form.locator('[data-save-status]');
        const revision = form.locator('input[name=revision]');
        assert.equal(await numeric.inputValue(), '');
        assert.equal(await slider.getAttribute('name'), null);
        assert.equal(await progress.innerText(), '0');
        assert.equal(await form.locator('[data-number-status]').innerText(), 'Belum dijawab');

        const assignmentUrl = reviewer.url();
        const unsavedAnswer = 'QA draf sebelum autosave';
        const autosaveRequests = [];
        const recordAutosave = request => {
            if (request.url() === assignmentUrl + '/draf' && request.method() === 'POST') autosaveRequests.push(request);
        };
        reviewer.on('request', recordAutosave);
        const [failedReview] = await Promise.all([
            reviewer.waitForResponse(response => response.url() === assignmentUrl + '/tinjau' && response.request().method() === 'POST'),
            form.evaluate((element, value) => {
                const answer = element.elements.namedItem('answers[q_long]');
                answer.value = value;
                answer.dispatchEvent(new Event('input', { bubbles: true }));
                element.requestSubmit(element.querySelector('button[type=submit]'));
            }, unsavedAnswer),
        ]);
        assert.equal(failedReview.status(), 302);
        assert.equal(new URL(await failedReview.headerValue('location'), base).href, assignmentUrl);
        assert.equal(await failedReview.request().headerValue('referer'), null);
        await validation.filter({ hasText: 'Jawaban wajib diisi.' }).waitFor();
        await form.locator('.has-question-error [data-question-error]').first().waitFor();
        await reviewer.waitForFunction(() => document.activeElement?.matches('.has-question-error'));
        await validation.locator('[data-validation-target]').last().click();
        assert.ok(await reviewer.evaluate(() => document.activeElement?.matches('.has-question-error')));
        assert.equal(await revision.inputValue(), '1');
        assert.equal(await form.locator('textarea[name="answers[q_long]"]').inputValue(), unsavedAnswer);
        assert.equal(await progress.innerText(), '1');
        reviewer.off('request', recordAutosave);
        assert.equal(autosaveRequests.length, 0);
        console.log('PASS invalid credentials, invalid username format, successful login and incomplete review before autosave');

        async function expectSaved(action, predicate) {
            const response = reviewer.waitForResponse(res => {
                if (!res.url().endsWith('/draf') || !res.ok() || res.request().method() !== 'POST') return false;
                const payload = res.request().postDataJSON();
                return predicate(payload);
            });
            await action();
            const saved = await response;
            const result = await saved.json();
            await reviewer.waitForFunction(expected => document.querySelector('[data-autosave] input[name=revision]').value === String(expected), result.revision);
            await status.getByText('Draf tersimpan', { exact: true }).or(status.filter({ hasText: /^Draf tersimpan$/ })).waitFor({ state: 'visible' });
        }

        await expectSaved(async () => {
            await slider.focus();
            await slider.press('Home');
        }, payload => payload.answers.q_numeric === '0');
        assert.equal(await numeric.inputValue(), '0');
        assert.equal(await progress.innerText(), '2');

        // A failed autosave must never present the previous saved state as current.
        await reviewer.route(assignmentUrl + '/draf', route => route.abort('failed'), { times: 1 });
        const pending = await form.evaluate(element => {
            const answer = element.elements.namedItem('answers[q_long]');
            answer.value = 'QA pemulihan draf';
            answer.dispatchEvent(new Event('input', { bubbles: true }));
            return {
                message: element.querySelector('[data-save-status]').textContent,
                mobileMessage: element.querySelector('[data-mobile-save-status]').textContent,
                guarded: !window.dispatchEvent(new Event('beforeunload', { cancelable: true })),
            };
        });
        assert.equal(pending.message, 'Perubahan belum tersimpan…');
        assert.equal(pending.mobileMessage, pending.message);
        assert.ok(pending.guarded, 'Pending changes must warn before leaving');
        await status.filter({ hasText: 'Koneksi terganggu. Draf belum tersimpan.' }).waitFor();
        await reviewer.screenshot({ path: path.join(screenshots, 'reviewer-draft-recovery.png') });
        assert.ok(await reviewer.evaluate(() => !window.dispatchEvent(new Event('beforeunload', { cancelable: true }))), 'Failed save must retain leave protection');
        await expectSaved(() => form.locator('[data-save-retry]').click(),
            payload => payload.answers.q_long === 'QA pemulihan draf');
        assert.ok(await reviewer.evaluate(() => window.dispatchEvent(new Event('beforeunload', { cancelable: true }))), 'Saved draft must not block leaving');
        console.log('PASS immediate unsaved feedback, failed autosave and explicit retry with leave protection');

        const priorRevision = await revision.inputValue();
        await numeric.fill('101');
        await form.locator('[data-number-error]').waitFor({ state: 'visible' });
        await status.filter({ hasText: 'Periksa rentang nilai' }).waitFor({ state: 'visible' });
        assert.equal(await revision.inputValue(), priorRevision);
        await expectSaved(() => numeric.fill('72.5'), payload => payload.answers.q_numeric === '72.5');
        await form.locator('[data-number-error]').waitFor({ state: 'hidden' });
        assert.ok(Math.abs(Number(await slider.inputValue()) - 72.5) <= 2.5);

        await expectSaved(() => na.check(), payload => payload.answers_na.q_numeric === '1' && !Object.hasOwn(payload.answers, 'q_numeric'));
        assert.ok(await numeric.isDisabled());
        assert.ok(await slider.isDisabled());
        await expectSaved(() => na.uncheck(), payload => payload.answers.q_numeric === '72.5' && !Object.hasOwn(payload.answers_na, 'q_numeric'));
        assert.equal(await numeric.inputValue(), '72.5');

        await expectSaved(async () => {
            await form.locator('input[name="answers[q_likert]"][value="opsi_5"]').check();
            await form.locator('input[name="answers[q_single]"][value="high"]').check();
            await form.locator('input[name="answers[q_multiple][]"][value="low"]').check();
            await form.locator('input[name="answers[q_multiple][]"][value="high"]').check();
            await form.locator('input[name="answers[q_short]"]').fill('QA singkat');
            await form.locator('textarea[name="answers[q_long]"]').fill('QA masukan panjang');
            await form.locator('input[name="answers[q_yes_no]"][value="opsi_2"]').check();
        }, payload => payload.answers.q_yes_no === 'opsi_2'
            && payload.answers.q_numeric === '72.5'
            && payload.answers.q_multiple?.length === 2
            && payload.answers.q_long === 'QA masukan panjang');

        await reviewer.reload({ waitUntil: 'networkidle' });
        assert.equal(await numeric.inputValue(), '72.5');
        assert.equal(await progress.innerText(), '7');
        assert.equal(await form.locator('[data-required-answered]').innerText(), String(await form.locator('[data-required="true"]').count()));
        assert.equal(await form.locator('[data-choice-count]').innerText(), '2 pilihan dipilih');
        assert.ok(await form.locator('input[name="answers[q_likert]"][value="opsi_5"]').isChecked());
        assert.ok(await form.locator('input[name="answers[q_single]"][value="high"]').isChecked());
        assert.ok(await form.locator('input[name="answers[q_multiple][]"][value="low"]').isChecked());
        assert.ok(await form.locator('input[name="answers[q_multiple][]"][value="high"]').isChecked());
        assert.ok(await form.locator('input[name="answers[q_yes_no]"][value="opsi_2"]').isChecked());
        assert.equal(await form.locator('input[name="answers[q_short]"]').inputValue(), 'QA singkat');
        assert.equal(await form.locator('textarea[name="answers[q_long]"]').inputValue(), 'QA masukan panjang');
        await reviewer.screenshot({ path: path.join(screenshots, 'reviewer-all-types-desktop.png'), fullPage: true });

        await reviewer.setViewportSize({ width: 390, height: 844 });
        assert.ok(await reviewer.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2));
        assert.equal(await form.locator('.form-footer').evaluate(element => getComputedStyle(element).position), 'static',
            'Mobile submit actions must not overlay answer controls');

        const visibleControls = await form.locator('.answer-option, [data-number-input], [data-number-slider]').evaluateAll(elements => elements.map(element => {
            const bounds = element.getBoundingClientRect();
            return { height: bounds.height, left: bounds.left, right: bounds.right };
        }));
        assert.ok(visibleControls.every(control => control.height >= 44 && control.left >= -2 && control.right <= 392));
        await reviewer.screenshot({ path: path.join(screenshots, 'reviewer-all-types-mobile.png'), fullPage: true });
        await reviewer.getByRole('button', { name: 'Tinjau Jawaban' }).click();
        await reviewer.getByRole('heading', { name: 'Tinjau Jawaban' }).waitFor({ state: 'visible' });
        await reviewer.getByText('72.5', { exact: true }).waitFor({ state: 'visible' });
        await reviewer.getByText('Rendah, Tinggi', { exact: true }).waitFor({ state: 'visible' });
        await reviewer.getByText('QA singkat', { exact: true }).waitFor({ state: 'visible' });
        await reviewer.locator('input[name=confirm]').check();
        await reviewer.getByRole('button', { name: 'Kirim Penilaian' }).click();
        await reviewer.getByRole('heading', { name: 'Penilaian Terkirim' }).waitFor({ state: 'visible' });
        await reviewer.reload({ waitUntil: 'networkidle' });
        assert.equal(await reviewer.locator('[data-autosave]').count(), 0);
        await reviewer.getByRole('link', { name: 'Kembali ke Penugasan' }).click();
        await reviewer.getByRole('link', { name: 'Lihat Status' }).waitFor({ state: 'visible' });
        console.log('PASS actual reviewer login, seven answer types, slider/manual synchronization, invalid range, N/A, autosave, reload, mobile touch targets, review, final submission and completed status');

        await reviewer.getByRole('button', { name: 'Keluar', exact: true }).click();
        await submitReviewerLogin(fixture.longPortalAccount.username, fixture.longPortalAccount.password);
        await reviewer.getByRole('link', { name: 'Mulai Penilaian', exact: true }).click();
        const guide = reviewer.locator('[data-dimension-guide]');
        const sections = form.locator('.question-section');
        assert.equal(await form.locator('[data-question]').count(), 100);
        assert.equal(await sections.count(), 10);
        await guide.locator('summary').click();
        await guide.scrollIntoViewIfNeeded();
        await reviewer.screenshot({ path: path.join(screenshots, 'reviewer-long-guide-mobile.png') });
        const lastLink = guide.locator('nav a').last();
        await lastLink.click();
        await reviewer.screenshot({ path: path.join(screenshots, 'reviewer-long-dimension-mobile.png') });
        assert.equal(await lastLink.locator('[data-dimension-progress]').count(), 1, 'Long instruments must show required progress per section');
        assert.equal(await lastLink.locator('[data-dimension-progress]').innerText(), '0/10 wajib');
        assert.ok(await sections.last().evaluate(element => document.activeElement === element), 'Section jump must also move keyboard focus');
        const question = sections.last().locator('[data-question]').first();
        const radio = question.locator('input[type=radio]').first();
        const code = await question.getAttribute('data-question-code');
        const value = await radio.getAttribute('value');
        await expectSaved(() => radio.check(), payload => payload.answers[code] === value);
        assert.equal(await lastLink.locator('[data-dimension-progress]').innerText(), '1/10 wajib');
        await sections.last().getByRole('link', { name: 'Daftar bagian' }).click();
        assert.ok(await guide.evaluate(element => element.open && document.activeElement === element.querySelector('summary')));
        await reviewer.screenshot({ path: path.join(screenshots, 'reviewer-long-guide-completed-mobile.png') });
        await reviewer.reload({ waitUntil: 'networkidle' });
        await guide.locator('summary').click();
        assert.equal(await lastLink.locator('[data-dimension-progress]').innerText(), '1/10 wajib');
        for (const width of [320, 390, 1440]) {
            await reviewer.setViewportSize({ width, height: 844 });
            assert.ok(await reviewer.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), 'Long form overflow at ' + width);
        }
        await guide.scrollIntoViewIfNeeded();
        await reviewer.screenshot({ path: path.join(screenshots, 'reviewer-long-guide-desktop.png') });
        console.log('PASS 100-question reviewer section navigation, required progress, focus, autosave persistence, 320/390/1440px');

    } catch (error) {
        if (await reviewer.locator('[data-autosave]').count()) {
            await reviewer.screenshot({ path: path.join(screenshots, 'reviewer-qa-failure.png'), fullPage: true }).catch(() => {});
        }
        throw error;
    } finally {
        await reviewer.close();
    }
    // Exercise the existing Filament login, dashboards and menu landing pages
    // with synthetic users for the other configured administrative roles.
    const common = expectedWorkflow.slice(0, 4);
    for (const [role, title, routes, denied] of [
        ['super_admin', 'Pusat Kendali Assessment360', [...expectedWorkflow, ...systemPaths], null],
        ['hr', 'Ruang Kerja SDM', expectedWorkflow, '/admin/settings'],
        ['analyst', 'Ruang Kerja Analis', [...common, '/admin/aggregate-results', '/admin/unit-analytics', '/admin/report-files'], '/admin/manage-assignments'],
        ['monitor', 'Pusat Monitoring', [...common, '/admin/completion-progress', '/admin/report-files'], '/admin/aggregate-results'],
    ]) {
        const target = role === 'hr' ? page : await browser.newPage({ viewport: { width: 1440, height: 1000 } });
        if (target !== page) {
            target.on('pageerror', error => errors.push(error.message));
            target.on('response', response => {
                if (response.status() >= 500) errors.push('HTTP ' + response.status() + ' ' + new URL(response.url()).pathname);
            });
        }
        try {
            await target.setViewportSize({ width: 1440, height: 1000 });
            if (target !== page) {
                await open(base + '/admin/login', target);
                await loginAdmin(target, 'browser-qa-' + role + '@example.test');
            }
            await open(base + '/admin', target);
            await target.getByText(title, { exact: true }).waitFor({ state: 'visible' });
            const paths = await target.locator('.fi-sidebar-nav a[href]').evaluateAll(links => links.map(link => new URL(link.href).pathname));
            assert.deepEqual(paths.filter(route => expectedWorkflow.includes(route) || systemPaths.includes(route)).sort(), [...routes].sort(), role + ' sidebar');
            for (const route of ['/admin', ...routes]) {
                await target.setViewportSize({ width: 1440, height: 1000 });
                await open(base + route, target);
                assert.equal(new URL(target.url()).pathname, route);
                for (const width of [1440, 390]) {
                    await target.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
                    assert.ok(await target.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), role + ' ' + route + ' overflow at ' + width);
                    if (route === '/admin') {
                        await target.screenshot({ path: path.join(screenshots, 'workspace-' + role + '-' + width + '.png') });
                    }
                }
            }
            const releasePath = {
                super_admin: '/admin/settings',
                hr: '/admin/employee-acknowledgements',
                analyst: new URL(fixture.reportUrl).pathname,
                monitor: '/admin/completion-progress',
            }[role];
            await open(base + releasePath, target);
            await checkReleasePage(target, role);
            if (role === 'super_admin') {
                await target.setViewportSize({ width: 1440, height: 1000 });
                await open(base + '/admin/role-permissions', target);
                await target.getByRole('link', { name: 'Kelola Peran Khusus' }).click();
                await target.waitForURL(url => url.pathname === '/admin/custom-admin-roles');
                await target.getByText('Analis Unit Browser QA', { exact: true }).waitFor();
                await target.getByRole('button', { name: 'Tambah Peran', exact: true }).click();
                const roleModal = target.locator('.fi-modal-window:visible').filter({ has: target.locator('input[id$=".name"]') }).last();
                await roleModal.locator('input[id$=".name"]').fill('QA Peran Penerbit');
                await roleModal.getByText('Setujui publikasi hasil', { exact: true }).click();
                await roleModal.getByText('Proses hasil', { exact: true }).waitFor();
                await target.screenshot({ path: path.join(screenshots, 'dyn02-role-editor-desktop.png') });
                await target.setViewportSize({ width: 390, height: 844 });
                assert.ok(await roleModal.evaluate(element => element.scrollWidth <= innerWidth + 2), 'Role editor mobile overflow');
                await target.screenshot({ path: path.join(screenshots, 'dyn02-role-editor-mobile.png') });
                await roleModal.locator('button[type=submit]').first().click();
                await roleModal.waitFor({ state: 'hidden' });
                await target.getByText('QA Peran Penerbit', { exact: true }).waitFor();
                // The shared-NAT fixture adds administrators; the scoped user may
                // no longer be on page one. Find it with native table search.
                await target.setViewportSize({ width: 1440, height: 1000 });
                await open(base + '/admin/users', target);
                await target.locator('.fi-ta-search-field input[type=search]').fill('Analis Unit Terbatas QA');
                await target.getByText('Analis Unit Terbatas QA', { exact: true }).waitFor({ state: 'visible' });
                await target.setViewportSize({ width: 390, height: 844 });
                await target.getByText('Analis Unit Terbatas QA', { exact: true }).scrollIntoViewIfNeeded();
                await target.screenshot({ path: path.join(screenshots, 'dyn02-user-scope-mobile.png') });
                await target.setViewportSize({ width: 1440, height: 1000 });
                await open(base + '/admin/settings', target);
                const masterHeading = target.getByText('Master Tindak Lanjut dan Alasan Administratif', { exact: true });
                await masterHeading.click();
                const codes = target.locator('input[id*="administrative_master_data.development."][id$=".code"]');
                const labels = target.locator('input[id*="administrative_master_data.development."][id$=".label"]');
                await codes.first().waitFor({ state: 'visible' });
                assert.equal(await codes.count(), 3);
                await codes.first().scrollIntoViewIfNeeded();
                await target.screenshot({ path: path.join(screenshots, 'dyn05-master-before-edit-desktop.png') });
                await target.getByRole('button', { name: 'Tambah pilihan', exact: true }).first().click();
                await codes.nth(3).waitFor({ state: 'visible' });
                await codes.nth(3).fill('browser_mentoring');
                await labels.nth(3).fill('Mentoring Browser QA');
                const invalidInputs = await target.locator('form[wire\\:submit="save"] :invalid').evaluateAll(inputs => inputs.map(input => ({ id: input.id, message: input.validationMessage })).filter(input => input.id));
                assert.deepEqual(invalidInputs, [], 'Settings HTML validation before save');
                const saveResponse = target.waitForResponse(response => {
                    if (response.request().method() !== 'POST') return false;
                    try {
                        return response.request().postDataJSON()?.components?.some(component => component.calls?.some(call => call.method === 'save'));
                    } catch { return false; }
                });
                const [saved] = await Promise.all([saveResponse, target.getByRole('button', { name: 'Simpan Pengaturan', exact: true }).click()]);
                assert.ok(saved.ok(), 'Settings save response failed');
                await target.getByRole('button', { name: 'Simpan Pengaturan', exact: true }).waitFor({ state: 'visible' });
                await target.waitForFunction(() => !document.querySelector('form[wire\\:submit="save"] button[type=submit]')?.hasAttribute('aria-disabled'));
                const formErrors = await target.locator('.fi-fo-field-wrp-error-message:visible').allTextContents();
                assert.deepEqual(formErrors, [], 'Settings server validation errors');
                await open(base + '/admin/settings', target);
                await masterHeading.click();
                await labels.nth(3).waitFor({ state: 'visible' });
                assert.equal(await labels.nth(3).inputValue(), 'Mentoring Browser QA');
                for (const width of [1440, 390]) {
                    await target.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
                    await labels.nth(3).scrollIntoViewIfNeeded();
                    assert.ok(await target.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), 'Master data editor overflow');
                    await target.screenshot({ path: path.join(screenshots, 'dyn05-master-' + width + '.png') });
                }
                console.log('PASS DYN-05 native master configuration add, save, reload on desktop/mobile');
            }
            if (role === 'hr') {
                for (const width of [1440, 390]) {
                    await target.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
                    await open(base + '/admin/development-plans', target);
                    const plan = target.getByRole('row').filter({ hasText: 'QA Rencana Pengembangan' });
                    await plan.getByText('QA Peserta Manual', { exact: true }).waitFor();
                    await plan.getByText('Ubah', { exact: true }).click();
                    const modal = target.locator('.fi-modal-window:visible').last();
                    const type = modal.locator('select[id*=".activities."][id$=".type"]');
                    await type.first().waitFor({ state: 'visible' });
                    assert.equal(await type.first().inputValue(), width === 1440 ? 'training' : 'browser_mentoring');
                    await modal.getByText('Penanggung Jawab (opsional)', { exact: true }).scrollIntoViewIfNeeded();
                    assert.ok(await modal.evaluate(element => element.scrollWidth <= innerWidth + 2), 'Development plan mobile overflow');
                    await target.screenshot({ path: path.join(screenshots, 'dyn05-development-' + width + '.png') });
                    await type.first().scrollIntoViewIfNeeded();
                    await target.screenshot({ path: path.join(screenshots, 'dyn05-development-type-' + width + '.png') });
                    if (width === 1440) {
                        await type.first().selectOption('browser_mentoring');
                        await modal.getByRole('button', { name: 'Simpan', exact: true }).click();
                        await modal.waitFor({ state: 'hidden' });
                    }
                }
                console.log('PASS DYN-05 HR development plan owner and configured activity type edit/reload desktop/mobile');
            }
            await target.emulateMedia({ colorScheme: 'dark' });
            await open(base + '/admin', target);
            await target.waitForFunction(() => document.documentElement.classList.contains('dark'));
            assert.ok(await target.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), role + ' dark workspace overflow');
            await target.screenshot({ path: path.join(screenshots, 'workspace-' + role + '-dark-mobile.png') });
            await target.setViewportSize({ width: 1440, height: 1000 });
            await target.screenshot({ path: path.join(screenshots, 'workspace-' + role + '-dark-desktop.png') });
            await target.emulateMedia({ colorScheme: 'light' });
            if (denied) assert.equal((await target.goto(base + denied)).status(), 403, role + ' forbidden route');
            console.log('PASS ' + role + ' dashboard and ' + routes.length + ' menu landing pages at 1440/390px');
        } catch (error) {
            await target.screenshot({ path: path.join(screenshots, 'dyn05-role-failure-' + role + '.png'), fullPage: true }).catch(() => {});
            console.log('Role QA errors: ' + JSON.stringify(await target.locator('.fi-fo-field-wrp-error-message:visible').allTextContents()));
            throw error;
        } finally {
            if (target !== page) await target.close();
        }
    }
    const scoped = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    try {
        await open(base + '/admin/login', scoped);
        await loginAdmin(scoped, 'browser-qa-scoped@example.test');
        await open(base + '/admin', scoped);
        await scoped.getByText('Cakupan akses:', { exact: false }).waitFor();
        await scoped.getByText('Analis Unit Browser QA', { exact: true }).waitFor();
        const scopedPaths = await scoped.locator('.fi-sidebar-nav a[href]').evaluateAll(links => links.map(link => new URL(link.href).pathname));
        assert.deepEqual(scopedPaths.filter(route => expectedWorkflow.includes(route) || systemPaths.includes(route)), ['/admin/aggregate-results', '/admin/unit-analytics']);
        await open(fixture.reportUrl, scoped);
        await checkReleasePage(scoped, 'scoped');
        assert.equal(await scoped.getByText('Ekspor Laporan', { exact: true }).count(), 0);
        await scoped.screenshot({ path: path.join(screenshots, 'dyn02-scoped-result-desktop.png') });
        await scoped.setViewportSize({ width: 390, height: 844 });
        await open(fixture.reportUrl, scoped);
        await scoped.getByText('Ringkasan Hasil Individu', { exact: true }).waitFor({ state: 'visible' });
        assert.ok(await scoped.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), 'Scoped result mobile overflow');
        await scoped.screenshot({ path: path.join(screenshots, 'dyn02-scoped-result-mobile.png'), fullPage: true });
        await scoped.emulateMedia({ colorScheme: 'dark' });
        await open(fixture.reportUrl, scoped);
        await scoped.waitForFunction(() => document.documentElement.classList.contains('dark'));
        await scoped.getByText('Ringkasan Hasil Individu', { exact: true }).waitFor({ state: 'visible' });
        await scoped.screenshot({ path: path.join(screenshots, 'dyn02-scoped-result-dark-mobile.png'), fullPage: true });
        assert.ok(await scoped.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), 'Scoped result dark mobile overflow');
        assert.equal((await scoped.goto(base + '/admin/report-files')).status(), 403);
        assert.equal((await scoped.goto(base + '/admin/custom-admin-roles')).status(), 403);
        console.log('PASS DYN-02 scoped analyst sidebar, result without export permission, desktop/mobile and forbidden routes');
    } finally {
        await scoped.close();
    }
    // DYN-06: provision via native SDM actions, then use actual employee login and CSRF forms.
    await page.setViewportSize({ width: 1440, height: 1000 });
    await open(base + '/admin/employee-acknowledgements');
    const employeeRow = page.getByRole('row').filter({ hasText: fixture.employeePortal.username });
    await employeeRow.getByText('Aksi pegawai', { exact: true }).click();
    await employeeRow.getByText('Buat / Reset Akun', { exact: true }).click();
    const provision = page.locator('.fi-modal-window:visible').last();
    const temporaryFields = page.locator('input[type=password]:visible');
    await temporaryFields.first().waitFor();
    assert.equal(await temporaryFields.count(), 2);
    await temporaryFields.nth(0).fill(process.env.BROWSER_QA_PASSWORD);
    await temporaryFields.nth(1).fill(process.env.BROWSER_QA_PASSWORD);
    await provision.getByRole('button', { name: 'Simpan akun', exact: true }).click();
    await provision.waitFor({ state: 'hidden' });
    await employeeRow.getByText('Kata sandi sementara', { exact: true }).waitFor();
    const employee = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    employee.on('pageerror', error => errors.push(error.message));
    employee.on('response', response => { if (response.status() >= 500) errors.push('HTTP ' + response.status() + ' ' + new URL(response.url()).pathname); });
    try {
        const login = await employee.goto(base + '/pegawai');
        assert.equal(login.status(), 200);
        await checkSkipLink(employee);
        await checkReleasePage(employee, 'employee-login');
        await employee.setViewportSize({ width: 320, height: 800 });
        await employee.getByLabel('Nomor pegawai').fill(fixture.employeePortal.username);
        await employee.getByLabel('Kata sandi', { exact: true }).fill('Wrong-synthetic-password');
        await employee.getByRole('button', { name: 'Masuk', exact: true }).click();
        await employee.locator('#portal-errors[role=alert]').waitFor();
        await checkFieldError(employee.locator('#username'));
        assert.equal(await employee.locator('#password').inputValue(), '');
        await employee.screenshot({ path: path.join(screenshots, 'rev05-employee-login-recovery-320.png') });
        await employee.getByLabel('Nomor pegawai').fill(fixture.employeePortal.username);
        await employee.getByLabel('Kata sandi', { exact: true }).fill(process.env.BROWSER_QA_PASSWORD);
        await employee.getByRole('button', { name: 'Masuk', exact: true }).click();
        await employee.getByRole('heading', { name: 'Buat kata sandi pribadi' }).waitFor();
        assert.equal((await employee.goto(base + '/pegawai/hasil/' + fixture.employeePortal.result)).status(), 403);
        await employee.goto(base + '/pegawai');
        const personalPassword = process.env.BROWSER_QA_PASSWORD + '-employee';
        await employee.getByLabel('Kata sandi baru', { exact: true }).fill(personalPassword);
        await employee.getByLabel('Ulangi kata sandi baru', { exact: true }).fill(process.env.BROWSER_QA_PASSWORD);
        await employee.getByRole('button', { name: 'Simpan kata sandi' }).click();
        await employee.locator('#portal-errors[role=alert]').waitFor();
        await checkFieldError(employee.locator('#password'));
        assert.equal(await employee.locator('#password').inputValue(), '');
        assert.equal(await employee.locator('#password_confirmation').inputValue(), '');
        await employee.screenshot({ path: path.join(screenshots, 'rev05-employee-password-recovery-320.png') });
        await employee.getByLabel('Kata sandi baru', { exact: true }).fill(personalPassword);
        await employee.getByLabel('Ulangi kata sandi baru', { exact: true }).fill(personalPassword);
        await employee.getByRole('button', { name: 'Simpan kata sandi' }).click();
        await employee.getByRole('heading', { name: 'Hasil Saya' }).waitFor();
        assert.equal((await employee.goto(base + '/pegawai/hasil/' + fixture.employeePortal.otherResult)).status(), 404);
        const resultPage = await employee.goto(base + '/pegawai/hasil/' + fixture.employeePortal.result);
        assert.equal(resultPage.status(), 200);
        assert.match(resultPage.headers()['cache-control'], /no-store/);
        await employee.getByRole('heading', { name: 'Skor agregat' }).waitFor();
        await checkReleasePage(employee, 'employee-result');
        assert.equal(await employee.getByText('Rekan Sejawat', { exact: true }).count(), 0);
        for (const width of [1440, 390]) {
            await employee.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
            assert.ok(await employee.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), 'Employee result overflow at ' + width);
            await employee.screenshot({ path: path.join(screenshots, 'dyn06-employee-result-' + width + '.png'), fullPage: true });
        }
        await employee.setViewportSize({ width: 320, height: 800 });
        await employee.getByLabel('Saya telah menerima dan membaca hasil penilaian ini.').check();
        await employee.getByLabel('Saya meminta klarifikasi SDM atas tanggapan ini.').check();
        await employee.getByRole('button', { name: 'Kirim konfirmasi' }).click();
        await employee.locator('#portal-errors[role=alert]').waitFor();
        await checkFieldError(employee.locator('#response'));
        assert.ok(await employee.locator('[name=confirmed]').isChecked());
        assert.ok(await employee.locator('[name=clarification_requested]').isChecked());
        await employee.screenshot({ path: path.join(screenshots, 'rev05-employee-clarification-recovery-320.png'), fullPage: true });
        await employee.getByLabel('Tanggapan (opsional, maksimal 2.000 karakter)').fill('Mohon klarifikasi sintetis terkait hasil.');
        await employee.getByRole('button', { name: 'Kirim konfirmasi' }).click();
        await employee.getByText('Menunggu klarifikasi', { exact: false }).waitFor();
        await open(base + '/admin/employee-acknowledgements');
        await employeeRow.getByText('Menunggu klarifikasi', { exact: true }).waitFor();
        for (const width of [1440, 390]) {
            await page.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
            await open(base + '/admin/employee-acknowledgements');
            if (width === 390) await page.waitForFunction(() => {
                const sidebar = document.querySelector('.fi-sidebar');
                return !sidebar || !sidebar.getClientRects().length || sidebar.getBoundingClientRect().right <= 1;
            });
            assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), 'Employee monitoring overflow at ' + width);
            await page.screenshot({ path: path.join(screenshots, 'dyn06-sdm-monitoring-' + width + '.png'), fullPage: true });
        }
        await page.setViewportSize({ width: 1440, height: 1000 });
        await employeeRow.getByText('Aksi pegawai', { exact: true }).click();
        await employeeRow.getByText('Selesaikan Klarifikasi', { exact: true }).click();
        const resolution = page.locator('.fi-modal-window:visible').last();
        await resolution.locator('textarea:visible').fill('Klarifikasi sintetis selesai.');
        await resolution.getByRole('button', { name: 'Simpan klarifikasi', exact: true }).click();
        await resolution.waitFor({ state: 'hidden' });
        await employee.reload();
        await employee.getByText('Klarifikasi sintetis selesai.', { exact: true }).waitFor();
        await employee.screenshot({ path: path.join(screenshots, 'dyn06-employee-clarification-mobile.png'), fullPage: true });
        await employee.getByRole('button', { name: 'Keluar' }).click();
        await employee.getByRole('heading', { name: 'Masuk untuk melihat hasil' }).waitFor();
        assert.equal((await employee.goto(base + '/pegawai/hasil/' + fixture.employeePortal.result)).status(), 403);
        console.log('PASS DYN-06 native SDM provisioning, isolated employee login, own result and confirmation/clarification on desktop/mobile');
    } finally {
        await employee.close();
    }
    assert.equal(errors.length, 0, 'Browser or HTTP errors: ' + errors.join('; '));
} catch (error) {
    await page.screenshot({ path: path.join(screenshots, 'failure.png'), fullPage: true }).catch(() => {});
    throw error;
} finally {
    await browser.close();
}
