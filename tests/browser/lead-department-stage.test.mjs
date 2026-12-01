import assert from 'node:assert/strict';
import path from 'node:path';
import { test } from 'node:test';
import { chromium } from '@playwright/test';
import { build } from 'esbuild';

const bundle = await build({
    stdin: {
        contents: `import React from 'react';
            import { createRoot } from 'react-dom/client';
            import LeadDetails from './resources/js/pages/admin/LeadDetails.jsx';
            const root = createRoot(document.getElementById('root'));
            window.renderLead = (portal, lead, user, query) => {
                window.pageUrl = portal + '/leads/7' + query;
                window.requests = [];
                root.render(React.createElement(LeadDetails, {
                    key: window.pageUrl, portalBase: portal, currentUser: user,
                    lead: { id: 7, first_name: 'Synthetic', last_name: 'Lead', ...lead },
                    stageLists: { education: ['School Enrolment', 'Started Course'], immigration: ['For Assessment', 'Visa Lodged'] },
                    statuses: ['New Leads', 'Qualified'],
                }));
            };`,
        resolveDir: process.cwd(),
    },
    alias: { '@': path.resolve('resources/js'), '@assets': path.resolve('resources/assets') },
    loader: { '.css': 'empty', '.png': 'dataurl', '.jpg': 'dataurl' },
    bundle: true, write: false, format: 'iife', jsx: 'automatic',
    plugins: [{ name: 'inertia-test', setup(plugin) {
        plugin.onResolve({ filter: /^@inertiajs\/react$/ }, args => ({ path: args.path, namespace: 'inertia-test' }));
        plugin.onLoad({ filter: /.*/, namespace: 'inertia-test' }, () => ({ contents: `
            import React from 'react';
            export const Head = () => null;
            export const Link = ({ href, children }) => React.createElement('a', { href }, children);
            export const usePage = () => ({ url: window.pageUrl, props: {} });
            export const useForm = () => ({ data: {}, errors: {} });
            export const router = { post(url, data, options) {
                window.requests.push({ url, data });
                options.onFinish?.();
            }};
        `, resolveDir: process.cwd() }));
    }}],
});

test('a shared lead keeps its Education picker after endorsement, with Immigration shown alongside', async () => {
    const channel = process.env.PLAYWRIGHT_CHANNEL;
    const browser = await chromium.launch({ headless: true, ...(channel ? { channel } : {}) });
    const lead = {
        is_student: true, is_immigration_case: true,
        education_stage: 'School Enrolment', immigration_stage: 'Visa Lodged',
    };
    try {
        const page = await browser.newPage();
        await page.setContent('<div id="root"></div>');
        await page.addScriptTag({ content: bundle.outputFiles[0].text });
        for (const [portal, role, query] of [
            ['/portal/education', 'education', ''],
            ['/admin', 'education', ''],
            ['/admin', 'admin', '?nav=students'],
        ]) {
            await page.evaluate(([portal, lead, role, query]) => window.renderLead(portal, lead, { role }, query), [portal, lead, role, query]);
            const picker = page.getByTitle('Change Education stage');
            await picker.click();
            assert.match(await picker.textContent(), /School Enrolment/);
            assert.match(await page.getByText('Immigration', { exact: true }).locator('..').textContent(), /Visa Lodged/);
            assert.equal(await page.getByRole('option', { name: 'Visa Lodged' }).count(), 0);
            await page.getByRole('option', { name: 'Started Course' }).click();
            assert.deepEqual(await page.evaluate(() => window.requests), [{
                url: '/admin/leads/7/stage', data: { status: 'Started Course', field: 'education_stage' },
            }]);
        }

        await page.evaluate(lead => window.renderLead('/portal/immigration', lead, { role: 'immigration_manager' }, ''), lead);
        const immigrationPicker = page.getByTitle('Click to change stage');
        await immigrationPicker.click();
        assert.match(await immigrationPicker.textContent(), /Visa Lodged/);
        await page.getByRole('option', { name: 'For Assessment' }).click();
        assert.deepEqual(await page.evaluate(() => window.requests), [{
            url: '/admin/leads/7/stage', data: { status: 'For Assessment', field: 'immigration_stage' },
        }]);

        await page.evaluate(() => window.renderLead('/portal/education', { status: 'New Leads' }, { role: 'education' }, ''));
        await page.getByTitle('Click to change stage').click();
        await page.getByRole('option', { name: 'Qualified' }).click();
        assert.deepEqual(await page.evaluate(() => window.requests), [{
            url: '/admin/leads/7/stage', data: { status: 'Qualified', field: 'status' },
        }]);
    } finally {
        await browser.close();
    }
});
