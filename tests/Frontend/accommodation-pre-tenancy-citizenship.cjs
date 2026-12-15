const assert = require('node:assert/strict');
const { buildSync } = require('esbuild');
const Module = require('node:module');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const dom = new JSDOM('<div id="root"></div>', { url: 'https://luvep.test/apply/pre-tenancy' });
for (const key of ['window', 'document', 'HTMLElement', 'Event', 'File', 'FormData']) global[key] = dom.window[key];
Object.defineProperty(global, 'navigator', { value: dom.window.navigator, configurable: true });
global.IS_REACT_ACT_ENVIRONMENT = true;
const React = require('react');
const { createRoot } = require('react-dom/client');

const posts = [];
const uploads = [];
const axios = { post: async (url, data) => {
    const file = data.get('file');
    uploads.push({ url, file: file.name, applicant: data.get('applicant'), kind: data.get('kind') });
    return { data: { token: 'token-' + file.name, name: file.name } };
} };
const inertia = {
    Head: () => null,
    useForm(initial) {
        const [data, updateData] = React.useState(initial);
        const [errors, setErrors] = React.useState({ visa: 'Upload a visa first.' });
        return {
            data,
            errors,
            setData: (key, value) => updateData(typeof key === 'function' ? key : previous => ({ ...previous, [key]: value })),
            clearErrors: (...keys) => setErrors(previous => Object.fromEntries(Object.entries(previous).filter(([name]) => !keys.includes(name)))),
            post: (url, options) => posts.push({ url, data, options }),
        };
    },
};
const file = path.resolve('resources/js/pages/accommodation/PreTenancyForm.jsx');
const compiled = buildSync({
    entryPoints: [file], bundle: true, write: false, format: 'cjs', platform: 'node', jsx: 'automatic',
    external: ['react', 'react/jsx-runtime', '@inertiajs/react', 'lucide-react', 'axios'],
}).outputFiles[0].text;
const page = new Module(file, module);
page.paths = module.paths;
page.require = name => name === '@inertiajs/react' ? inertia : name === 'axios' ? axios : module.require(name);
page._compile(compiled, file);

const citizen = 'New Zealand citizen';
const visaType = 'Permanent Resident Visa';
const root = createRoot(document.getElementById('root'));
const input = id => document.getElementById(id);
const select = (value, id = 'applicant-visa-type') => React.act(async () => {
    const choice = input(id);
    choice.value = value;
    choice.dispatchEvent(new Event('change', { bubbles: true }));
});
const upload = (id, name) => React.act(async () => {
    const field = input(id);
    Object.defineProperty(field, 'files', { value: [new File(['test'], name, { type: 'application/pdf' })] });
    field.dispatchEvent(new Event('change', { bubbles: true }));
});

(async () => {
    await React.act(async () => root.render(React.createElement(page.exports.default, {
        token: 'general', general: true, citizenshipOption: citizen, options: { visa_types: [visaType] },
    })));
    assert.equal(document.querySelector('label[for="applicant-visa-type"]').textContent.trim(), 'Citizenship or Visa Type');
    assert.deepEqual([...input('applicant-visa-type').options].map(option => option.value), ['', citizen, visaType]);
    await select(visaType);
    await upload('visa', 'visa.pdf');
    await upload('valid_id', 'id.pdf');

    await select(citizen);
    assert.equal(input('visa'), null);
    assert.ok(input('valid_id'));
    await React.act(async () => document.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
    assert.equal(posts[0].url, '/apply/pre-tenancy');
    assert.equal(posts[0].data.visa_type, citizen);
    assert.equal(posts[0].data.visa, null);
    assert.equal(posts[0].data.valid_id.name, 'id.pdf');

    await select(visaType);
    assert.ok(input('visa'));
    assert.doesNotMatch(document.body.textContent, /visa\.pdf|Upload a visa first/);
    assert.match(document.body.textContent, /id\.pdf/);
    await React.act(async () => document.querySelectorAll('input[name=has_occ]')[1].click());
    assert.ok(input('occupant-0-valid-id'));
    assert.ok(input('occupant-0-visa'));
    assert.equal(input('occupant-0-valid-id').closest('section').querySelector('input[type=date]').value, '');
    await upload('occupant-0-valid-id', 'second-id.pdf');
    await upload('occupant-0-visa', 'second-visa.pdf');
    await select(citizen, 'occupant-0-visa-type');
    assert.equal(input('occupant-0-visa'), null);
    assert.match(document.body.textContent, /second-id.pdf/);
    const add = [...document.querySelectorAll('button')].find(button => button.textContent.includes('Add another subtenant'));
    await React.act(async () => add.click());
    await upload('occupant-1-valid-id', 'third-id.pdf');
    await upload('occupant-1-visa', 'third-visa.pdf');
    const remove = [...document.querySelectorAll('button')].find(button => button.textContent.includes('Remove'));
    await React.act(async () => remove.click());
    await React.act(async () => document.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
    assert.equal(posts[1].data.occupants.length, 1);
    assert.equal(posts[1].data.occupants[0].valid_id, 'token-third-id.pdf');
    assert.equal(posts[1].data.occupants[0].visa, 'token-third-visa.pdf');
    assert.equal(uploads.length, 4);
    assert.notEqual(uploads[0].applicant, uploads[2].applicant);
    assert.ok(uploads.every(upload => upload.url === '/apply/pre-tenancy/occupant-document'));
    await React.act(async () => posts[1].options.onSuccess({ props: { flash: { error: "Please try submitting again." } } }));
    assert.ok(document.querySelector("form"));
    assert.match(document.querySelector("[role=alert]").textContent, /Please try submitting again/);
    await React.act(async () => root.unmount());
    dom.window.close();
    console.log('Pre-Tenancy citizenship UI passed: option, separate uploads before birthdate, citizen waiver, and safe tenant removal.');
})().catch(error => { console.error(error); process.exitCode = 1; });
