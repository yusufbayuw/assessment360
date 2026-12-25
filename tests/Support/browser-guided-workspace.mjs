import assert from 'node:assert/strict';
import { readFile, mkdir } from 'node:fs/promises';
import { createRequire } from 'node:module';
import path from 'node:path';

const runnerTemp = process.env.RUNNER_TEMP;
assert.ok(runnerTemp && process.env.GITHUB_ACTIONS === 'true');
const { chromium } = createRequire(path.join(runnerTemp, 'assessment360-browser-tool', 'package.json'))('playwright-core');
const fixture = JSON.parse(await readFile(path.join(runnerTemp, 'assessment360-browser.json'), 'utf8'));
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
    assert.ok((await page.goto(base + url, { waitUntil: 'domcontentloaded' }))?.ok());
    await page.waitForFunction(() => Boolean(window.Livewire && window.Alpine));
}
async function capture(name) {
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), name + ' document overflow');
    await page.screenshot({ path: path.join(screenshots, name + '.png'), animations: 'disabled' });
}
async function primary(label, period, pathName, filter = false) {
    const section = page.getByText('Pekerjaan berikutnya', { exact: true }).locator('xpath=ancestor::section[1]');
    const link = section.getByRole('link', { name: label, exact: true });
    await link.waitFor();
    assert.equal(await section.getByRole('link').count(), 1);
    const url = new URL(await link.getAttribute('href'), base);
    assert.equal(url.pathname, pathName);
    assert.equal(url.searchParams.get(filter ? 'filters[id][value]' : 'period'), String(period));
    assert.ok(await link.evaluate(element => {
        const rect = element.getBoundingClientRect();
        return rect.left >= 0 && rect.right <= innerWidth + 2;
    }), 'Primary action fits viewport');
    return link;
}

try {
    await open('/admin/login');
    await page.locator('input[type=email]').fill('browser-qa@example.test');
    await page.locator('input[id$=".password"]').fill(process.env.BROWSER_QA_PASSWORD);
    await page.locator('button[type=submit]').click();
    await page.waitForURL(url => url.pathname === '/admin' || url.pathname === '/admin/');
    for (const width of [1440, 390, 320]) {
        await page.setViewportSize({ width, height: width < 768 ? 844 : 1000 });
        await open('/admin?period=' + fixture.guidedDraft);
        await page.getByText('Persiapan (saat ini)', { exact: true }).waitFor();
        await page.getByText('Periode masih draf.', { exact: false }).waitFor();
        const edit = await primary('Kelola periode terpilih', fixture.guidedDraft, '/admin/assessment-periods', true);
        assert.equal(await page.getByRole('link', { name: 'Terbitkan akun internal massal', exact: true }).count(), 0);
        await capture('ux01-draft-' + width);
        await edit.click();
        await page.waitForURL(url => url.pathname === '/admin/assessment-periods');

        await open('/admin?period=' + fixture.portalPeriod);
        await page.getByText('Pelaksanaan (saat ini)', { exact: true }).waitFor();
        const monitor = await primary('Tindak lanjuti pengisian', fixture.portalPeriod, '/admin/completion-progress');
        await capture('ux01-open-' + width);
        await monitor.click();
        await page.waitForURL(url => url.pathname === '/admin/completion-progress');

        await open('/admin?period=' + fixture.reportPeriod);
        const section = page.getByText('Pekerjaan berikutnya', { exact: true }).locator('xpath=ancestor::section[1]');
        await section.getByText('Hasil telah dipublikasikan dan berlaku.', { exact: false }).waitFor();
        const reports = section.getByRole('link', { name: 'Laporan penilaian', exact: true });
        const reportUrl = new URL(await reports.getAttribute('href'), base);
        assert.equal(reportUrl.searchParams.get('filters[assessment_period_id][value]'), String(fixture.reportPeriod));
        assert.equal(await section.getByRole('link').count(), 1);
        await capture('ux01-published-' + width);

        await open('/admin/reviewer-accounts?filters[assessment_period_id][value]=' + fixture.portalPeriod);
        const row = page.locator('tr.fi-ta-row').filter({ hasText: fixture.portalAccount.username });
        await row.waitFor();
        await row.getByText(/Kredensial: /).waitFor();
        await row.getByText('0 / 1 selesai', { exact: true }).waitFor();
        const recipient = row.locator('.fi-ta-cell-recipient-display');
        assert.equal(await recipient.isVisible(), width >= 768);
        if (width < 768) {
            const labels = await row.locator('.fi-ta-cell-label:visible').allTextContents();
            assert.deepEqual(labels.map(label => label.trim()), ['Nama Pengguna', 'Akses', 'Penugasan', 'Batas Akses', 'Periode']);
        }
        await capture('ux04-accounts-' + width);
        await row.getByRole('button', { name: 'Aksi akun', exact: true }).click();
        await page.getByRole('menuitem', { name: 'Detail akun', exact: true }).click();
        const modal = page.locator('.fi-modal-window:visible').last();
        await modal.getByText('Detail akun penilai', { exact: true }).waitFor();
        await modal.getByText('Penerima', { exact: true }).waitFor();
        await modal.getByText(fixture.portalAccount.username, { exact: true }).waitFor();
        assert.equal(await modal.getByRole('button', { name: 'Simpan', exact: true }).count(), 0);
        await capture('ux04-detail-' + width);
        await modal.locator('.fi-modal-footer').getByRole('button', { name: 'Tutup', exact: true }).click();
        console.log('PASS UX-01/04 contextual single CTA, draft/open/published continuity, account summary and read-only detail at ' + width + ' px');
    }
    await open('/admin/map-reviewers?period=' + fixture.portalPeriod);
    await page.getByRole('heading', { name: 'Atur Penugasan Penilai', exact: true }).waitFor();
    await page.locator('label').filter({ hasText: 'Cara Menentukan Penilai' }).waitFor();
    const manage = page.locator('#fi-main-content').getByRole('link', { name: 'Penugasan yang Sudah Dibuat', exact: true });
    await manage.waitFor();
    assert.equal(new URL(await manage.getAttribute('href'), base).searchParams.get('period'), String(fixture.portalPeriod));
    await capture('ux03-mapping-320');
    await manage.click();
    await page.waitForURL(url => url.pathname === '/admin/manage-assignments');
    assert.deepEqual(errors, []);
    console.log('PASS UX-03 consistent labels without route changes');
} catch (error) {
    await page.screenshot({ path: path.join(screenshots, 'ux-error.png'), animations: 'disabled' });
    throw error;
} finally {
    await browser.close();
}
