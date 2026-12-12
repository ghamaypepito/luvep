import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { test } from 'node:test';
import { build } from 'esbuild';
import { compile } from '@tailwindcss/node';
import { chromium } from '@playwright/test';

const title = 'Bachelor of Engineering Technology – Mechanical and Advanced Manufacturing Engineering';
const overview = 'First paragraph about the programme and its entry requirements.\n\nSecond paragraph with the complete programme description.';
const programmes = Array.from({ length: 21 }, (_, index) => ({
    id: index + 1,
    title: index === 0 ? title : 'Programme ' + (index + 1),
    slug: 'programme-' + (index + 1),
    description: index === 0 ? overview : '',
    level: 7,
    category: 'bachelors',
    status: 'draft',
    school: { id: 1, name: 'Example Polytechnic' },
    location: 'Auckland',
}));
const source = await readFile('resources/js/pages/admin/Programs.jsx', 'utf8');
const tailwind = await compile('@import "tailwindcss" source(none);', {
    base: process.cwd(),
    onDependency() {},
});
const css = tailwind.build(source.split(/[\s"'`]+/));
const bundle = await build({
    stdin: {
        contents: [
            "import React from 'react';",
            "import { createRoot } from 'react-dom/client';",
            "import { createInertiaApp } from '@inertiajs/react';",
            "import Programs from './resources/js/pages/admin/Programs.jsx';",
            "window.renderPrograms = (programs) => createInertiaApp({",
            "    page: { component: 'Programs', props: { programs, portalBase: '/portal/education' }, url: '/', version: null },",
            "    resolve: () => Programs,",
            "    setup: ({ el, App, props }) => createRoot(el).render(React.createElement(App, props)),",
            "});",
        ].join('\n'),
        resolveDir: process.cwd(),
        loader: 'jsx',
    },
    alias: { '@': path.resolve('resources/js'), '@assets': path.resolve('resources/assets') },
    loader: { '.png': 'empty' },
    bundle: true,
    write: false,
    format: 'iife',
    jsx: 'automatic',
});

test('programme titles wrap and overviews reveal complete text without editing', async () => {
    const browser = await launch();
    try {
        const page = await mount(browser, { width: 900, height: 720 });
        const row = page.getByRole('row').filter({ hasText: title });
        const name = row.getByText(title, { exact: true });
        await name.waitFor();
        const layout = await name.evaluate((element) => {
            const range = document.createRange();
            range.selectNodeContents(element);
            return { lines: range.getClientRects().length, overflow: element.scrollWidth > element.clientWidth };
        });
        assert.ok(layout.lines > 1);
        assert.equal(layout.overflow, false);

        const text = row.getByText('Second paragraph', { exact: false });
        assert.equal(await text.isVisible(), false);
        await row.getByText('Program overview', { exact: true }).click();
        assert.equal(await text.isVisible(), true);
        assert.equal(await text.textContent(), overview);
        await row.getByText('Program overview', { exact: true }).click();
        assert.equal(await text.isVisible(), false);
    } finally {
        await browser.close();
    }
});

test('last-row Actions are reachable on every page, including a horizontally scrolled table', async () => {
    const browser = await launch();
    try {
        const page = await mount(browser, { width: 760, height: 590 });
        const actions = page.getByRole('button', { name: 'Actions', exact: true });
        const menu = page.getByRole('group', { name: 'Program actions' });
        for (const id of [10, 20, 21]) {
            const trigger = actions.last();
            await trigger.scrollIntoViewIfNeeded();
            await trigger.click();
            await menu.waitFor();
            assert.equal(await trigger.getAttribute('aria-expanded'), 'true');
            assert.equal(await menu.getByRole('link', { name: 'View Public' }).getAttribute('href'), '/program-details/programme-' + id);
            for (const item of await menu.locator('button, a').all()) {
                assert.equal(await item.evaluate((element) => {
                    const rect = element.getBoundingClientRect();
                    const hit = document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2);
                    return element.contains(hit);
                }), true);
            }
            if (id === 10) {
                await trigger.click();
                assert.equal(await menu.count(), 0);
                await trigger.click();
                await menu.waitFor();
            }
            if (id === 21) {
                await menu.getByRole('button', { name: 'Edit', exact: true }).click();
                await page.getByText('Edit Program', { exact: true }).waitFor();
                assert.equal(await page.getByPlaceholder('e.g. NZ Diploma in Enrolled Nursing').inputValue(), 'Programme 21');
                continue;
            }
            await page.keyboard.press('Escape');
            assert.equal(await menu.count(), 0);
            assert.equal(await trigger.evaluate(element => document.activeElement === element), true);
            await page.getByRole('button', { name: 'Next', exact: true }).click();
        }
    } finally {
        await browser.close();
    }
});

function launch() {
    return chromium.launch({ headless: true, ...(process.env.PLAYWRIGHT_CHANNEL ? { channel: process.env.PLAYWRIGHT_CHANNEL } : {}) });
}

async function mount(browser, viewport) {
    const page = await browser.newPage({ viewport });
    await page.route('https://program-list.test/', route => route.fulfill({
        contentType: 'text/html',
        body: '<html><body><div id="app"></div></body></html>',
    }));
    await page.goto('https://program-list.test/');
    await page.addStyleTag({ content: css });
    await page.addScriptTag({ content: bundle.outputFiles[0].text });
    await page.evaluate(data => window.renderPrograms(data), programmes);
    return page;
}
