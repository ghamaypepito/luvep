const assert = require("node:assert/strict");
const path = require("node:path");
const Module = require("node:module");
const { test } = require("node:test");
const { buildSync } = require("esbuild");
const { JSDOM } = require("jsdom");
const React = require("react");
const { createRoot } = require("react-dom/client");

test("Immigration view is reversible, per user and safe when storage is unavailable", async () => {
    const dom = new JSDOM('<div id="app"></div>', { url: "https://portal.test/portal/immigration/dashboard" });
    global.window = dom.window;
    global.document = window.document;
    global.IS_REACT_ACT_ENVIRONMENT = true;
    global.fetch = async () => ({ ok: true, json: async () => ({ notifications: [] }) });
    const user = { id: 14, role: "immigration_manager" };
    const inertia = {
        usePage: () => ({ props: { auth: { user } } }),
        Link: ({ children, href }) => React.createElement("a", { href }, children),
        Head: () => null,
    };
    const entry = path.resolve("resources/js/components/layout/ImmigrationLayout.jsx");
    const source = buildSync({
        stdin: {
            resolveDir: process.cwd(),
            contents: `export { default as Layout } from "@/components/layout/ImmigrationLayout";
                       export { default as Dashboard } from "@/pages/portal/immigration/Dashboard";`,
        },
        alias: { "@": path.resolve("resources/js") },
        external: ["./DashboardLayout"], packages: "external", bundle: true,
        platform: "node", format: "cjs", jsx: "automatic", write: false,
    }).outputFiles[0].text;
    const loaded = new Module(entry, module);
    let nav;
    function Shell({ nav: items, children, immigration, viewSwitch }) {
        nav = JSON.stringify(items.map(item => [item.name, item.href, item.children?.map(c => c.href)]));
        return React.createElement("main", { "data-modern": immigration }, viewSwitch, children);
    }
    loaded.require = name => name === "@inertiajs/react" ? inertia : name === "./DashboardLayout" ? Shell : module.require(name);
    loaded._compile(source, entry);
    const { Layout, Dashboard } = loaded.exports;
    const root = createRoot(document.getElementById("app"));
    const render = child => React.act(async () => root.render(React.createElement(Layout, {}, child)));
    const toggle = () => React.act(async () => document.querySelector('[role="switch"]').click());
    const expectClassic = value => {
        assert.equal(document.querySelector('[role="switch"]').getAttribute("aria-checked"), String(value));
        assert.equal(document.querySelector("main").dataset.modern, String(!value));
    };
    const field = React.createElement("input");
    await render(field);
    expectClassic(false);
    const links = nav;
    document.querySelector("input").value = "unfinished search";
    await toggle();
    expectClassic(true);
    assert.equal(document.querySelector("input").value, "unfinished search");
    assert.equal(nav, links);
    user.id = 15;
    await render(field);
    expectClassic(false);
    user.id = 14;
    const total = { lodged: 5, approved: 2, declined: 0 };
    const months = Object.fromEntries(Array.from({ length: 12 }, (_, n) => [n + 1, total]));
    await render(React.createElement(Dashboard, {
        visa_statistics: { defaultYear: 2026, defaultMonth: 1, years: { 2026: { total, months } } },
    }));
    expectClassic(true);
    assert.ok(document.querySelector("#visa-year-comparison"));
    const period = document.querySelector('[aria-label="Period"]');
    await React.act(async () => {
        period.value = "monthly";
        period.dispatchEvent(new window.Event("change", { bubbles: true }));
    });
    await toggle();
    expectClassic(false);
    assert.ok(document.querySelector(".im-dashboard"));
    assert.equal(document.querySelector('[aria-label="Period"]').value, "monthly");
    Object.defineProperty(window, "localStorage", { get() { throw Error("Storage disabled"); } });
    user.id = 16;
    await render(field);
    expectClassic(false);
    await toggle();
    expectClassic(true);
    await React.act(async () => root.unmount());
    window.close();
});
