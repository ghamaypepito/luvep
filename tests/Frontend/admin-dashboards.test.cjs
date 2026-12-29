const test = require("node:test");
const assert = require("node:assert/strict");
const path = require("node:path");
const Module = require("node:module");
const { buildSync } = require("esbuild");
const { JSDOM } = require("jsdom");
const dom = new JSDOM('<div id="root"></div>', { url: "https://luvep.test/admin/dashboard" });
global.window = dom.window;
global.document = window.document;
global.IS_REACT_ACT_ENVIRONMENT = true;
const React = require("react");
const { act } = React;
const { createRoot } = require("react-dom/client");
const root = createRoot(document.getElementById("root"));
const result = buildSync({
    stdin: {
        contents: `export {default as Dashboard} from './resources/js/pages/admin/Dashboard.jsx';
        export {default as SuperDashboard} from './resources/js/pages/admin/SuperDashboard.jsx';`,
        resolveDir: process.cwd(),
        loader: "jsx",
    },
    bundle: true,
    write: false,
    format: "cjs",
    platform: "node",
    jsx: "automatic",
    external: ["react", "react-dom", "lucide-react"],
    loader: { ".css": "empty" },
    alias: {
        "@": path.resolve("resources/js"),
        "@inertiajs/react": path.resolve("tests/Frontend/helpers/ep-inertia.cjs"),
    },
});
const compiled = new Module(__filename);
compiled.paths = module.paths;
compiled._compile(result.outputFiles[0].text, __filename);
const { Dashboard, SuperDashboard } = compiled.exports;
const find = (s) => document.querySelector(s);
const click = async (name) =>
    act(async () => [...document.querySelectorAll("button")].find((b) => b.textContent === name).click());
const ticketSummary = {
    open_count: 9,
    recent: [{ id: 1, title: "Intake dates", ticket_ref: "TKT-DEMO", priority: "normal" }],
};

test("standard dashboard keeps ticket links live and limits the dashboard switch to super admins", async () => {
    for (const role of ["admin", "super_admin"]) {
        global.__epTestPage = { props: { auth: { user: { role } } } };
        await act(async () => root.render(React.createElement(Dashboard, { ticketSummary,
            period: "Week", today: "2026-12-29",
            months: [["Dec", 34]], kpis: { leads: 20, converted: 5, open_tasks: 3, bookings: 1 },
            bookings: [{ id: 33, service: "Consultation", date: "29 Dec 2026", status: "Confirmed" }],
        })));
        assert.equal(!!find('a[href="/admin/super-dashboard"]'), role === "super_admin");
        assert.equal(find(".tickets .count").textContent, "9 open");
        assert.match(find(".tickets a.row").textContent, /Intake dates/);
        assert.equal(find(".tickets a.row").getAttribute("href"), "/admin/system-tickets");
        assert.doesNotMatch(find(".lv-dashboard").textContent, /Sample data|revenue|Community growth|[$]/i);
        assert.deepEqual([...document.querySelectorAll(".metric strong")].map(el => el.textContent), ["20", "5", "3", "1"]);
        assert.equal(find(".mode [aria-current]").textContent, "Week");
        assert.equal(find(".mini").textContent, "25%");
        assert.match(find(".recent").textContent, /Consultation/);
        assert.equal(find(".bar").style.height, (34 / 36) * 100 + "%");
    }
});
test("super dashboard uses supplied totals, preserves all stages, tasks and lead links, and handles empty data", async () => {
    const props = {
        ticketSummary,
        kpis: { total_leads: 9876, open_tasks: 54 },
        sources: [{ source: "Referral", count: 6000 }],
        pipeline: Array.from({ length: 8 }, (_, i) => ({ stage: "Stage " + i, count: i })),
        taskByDept: [{ department: "education", open: 54, done_7d: 8, overdue: 6 }],
        recentDone: [{ id: 1, title: "Review", lead_id: 24, lead_name: "Test" }],
        upcomingBookings: [{ id: 3, lead_id: 25, name: "Booked" }],
        recentAssessments: [{ id: 26, name: "Applicant", ai_analysis_status: "completed" }],
        activity: [{ id: 4, action: "Updated" }],
    };
    await act(async () => root.render(React.createElement(SuperDashboard, props)));
    assert.equal(find(".metric strong").textContent, "9,876");
    assert.match(find(".legend").textContent, /Other \/ unspecified/);
    assert.match(find(".full").textContent, /Updated/);
    await click("Table");
    assert.deepEqual(
        [...document.querySelectorAll("tbody td")].map((e) => e.textContent),
        ["Education", "54", "6", "8"],
    );
    await click("All 8 stages");
    assert.equal(document.querySelectorAll(".stage").length, 8);
    await click("Done");
    for (const id of [24, 25, 26]) assert.ok(find(`a[href="/admin/leads/${id}"]`));
    await act(async () => root.render(React.createElement(SuperDashboard, {})));
    assert.match(find(".sources").textContent, /No leads/);
    assert.match(find(".tickets").textContent, /No open tickets/);
});
