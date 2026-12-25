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
async function toggleSection(modal, heading, expand) {
    const section = modal.getByText(heading, { exact: true }).locator('xpath=ancestor::section[1]');
    const toggle = section.locator('button[aria-expanded]').first();
    await toggle.waitFor({ state: 'visible' });
    assert.equal(await toggle.getAttribute('aria-expanded'), expand ? 'false' : 'true');
    await toggle.focus();
    await toggle.press('Enter');
    await page.waitForFunction(({ title, expanded }) => {
        const section = [...document.querySelectorAll('.fi-modal-window section')].find(node => node.querySelector('header')?.textContent.includes(title));
        return section?.querySelector('button[aria-expanded]')?.getAttribute('aria-expanded') === expanded;
    }, { title: heading, expanded: String(expand) });
}
try {
    await open('/admin/login');
    await page.locator('input[type=email]').fill('browser-qa@example.test');
    await page.locator('input[id$=".password"]').fill(process.env.BROWSER_QA_PASSWORD);
    await page.locator('button[type=submit]').click();
    await page.waitForURL(url => url.pathname === '/admin' || url.pathname === '/admin/');
    const nav = page.locator('.fi-sidebar-nav a[href]');
    const targets = ['/admin/instrument-templates', '/admin/instrument-versions', '/admin/issue-reviewer-accounts', '/admin/reviewer-accounts'];
    const paths = await nav.evaluateAll((nodes, targets) => nodes.map(x => new URL(x.href).pathname).filter(x => targets.includes(x)), targets);
    assert.deepEqual(paths, ['/admin/instrument-versions', '/admin/reviewer-accounts']);
    await capture('sim234-sidebar');
    console.log('PASS SIM-02/03 targeted navigation entries 4 -> 2');

    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
        await open('/admin/instrument-versions');
        await page.getByRole('heading', { name: 'Instrumen Penilaian', exact: true }).waitFor();
        await page.getByRole('button', { name: 'Buat Versi Instrumen', exact: true }).waitFor();
        await page.getByRole('button', { name: 'Lanjutkan Draf', exact: true }).waitFor();
        await capture('sim02-instruments-' + width);
        await page.getByRole('link', { name: 'Kelola Templat', exact: true }).click();
        await page.waitForURL(url => url.pathname === '/admin/instrument-templates');
        await page.getByRole('link', { name: 'Kembali ke Instrumen Penilaian', exact: true }).click();
        await page.waitForURL(url => url.pathname === '/admin/instrument-versions');

        await open('/admin/reviewer-accounts?filters[assessment_period_id][value]=' + fixture.portalPeriod);
        const issue = page.getByRole('link', { name: 'Terbitkan Akun', exact: true });
        const bulk = page.getByRole('link', { name: 'Terbitkan Massal', exact: true });
        await issue.waitFor();
        assert.equal(new URL(await issue.getAttribute('href'), base).searchParams.get('period'), String(fixture.portalPeriod));
        assert.equal(new URL(await bulk.getAttribute('href'), base).searchParams.get('period'), String(fixture.portalPeriod));
        await capture('sim03-accounts-' + width);
        await bulk.click();
        await page.waitForURL(url => url.pathname === '/admin/bulk-issue-reviewers');
        assert.equal(new URL(page.url()).searchParams.get('period'), String(fixture.portalPeriod));
        await page.getByText('QA Portal Penilai', { exact: true }).filter({ visible: true }).first().waitFor();
        console.log('PASS SIM-02/03 template round trip and bulk issuance 1 transition with period at ' + width + ' px');

        await open('/admin/assessment-periods');
        await page.getByRole('button', { name: /Buat.*Periode Penilaian/i }).click();
        const modal = page.locator('.fi-modal-window:visible').last();
        await modal.locator('input[id$=".name"]').waitFor({ state: 'visible' });
        await modal.getByText('Konfigurasi Dasar', { exact: true }).waitFor();
        await modal.getByText('Kebijakan publikasi: Maker-checker (dua pengguna)', { exact: true }).waitFor();
        const publishDate = modal.locator('input[id$=".publish_not_before"]');
        const rules = modal.getByText('Instrumen Default per Jabatan dan Kategori (opsional)', { exact: true });
        await publishDate.waitFor({ state: 'hidden' });
        await rules.waitFor({ state: 'hidden' });
        await capture('sim04-period-basic-' + width);
        await toggleSection(modal, 'Kebijakan dan Waktu Publikasi', true);
        await publishDate.waitFor({ state: 'visible' });
        await toggleSection(modal, 'Kebijakan dan Waktu Publikasi', false);
        await publishDate.waitFor({ state: 'hidden' });
        await toggleSection(modal, 'Instrumen Khusus Jabatan dan Kategori', true);
        await rules.waitFor({ state: 'visible' });
        await capture('sim04-period-advanced-' + width);
        assert.ok(await modal.evaluate(element => element.scrollWidth <= innerWidth + 2), 'Period modal overflow');
        console.log('PASS SIM-04 collapsed advanced settings, keyboard controls and active policy summary at ' + width + ' px');
    }
    assert.deepEqual(errors, []);
} catch (error) {
    await page.screenshot({ path: path.join(screenshots, 'sim234-error.png'), animations: 'disabled' });
    throw error;
} finally {
    await browser.close();
}
