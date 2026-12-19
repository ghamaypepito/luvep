import { chromium, expect } from "@playwright/test";

const browser = await chromium.launch();
const base = "http://127.0.0.1:8020";

async function openPrograms(role, route) {
    const page = await browser.newPage({ viewport: { width: 1550, height: 1050 } });
    await page.goto(base + "/login");
    await page.getByRole("textbox", { name: "Your Email" }).fill(role + "@qa.example.test");
    await page.getByLabel("Password", { exact: true }).fill("password");
    await page.getByRole("button", { name: "Login", exact: true }).click();
    await page.waitForURL(url => url.pathname !== "/login", { timeout: 15000 });
    const response = await page.goto(base + route);
    expect(response.status()).toBe(200);
    await expect(page.getByRole("table").getByText("QA Engineering Diploma", { exact: true })).toBeVisible();
    return page;
}

try {
    const page = await openPrograms("education", "/portal/education/programs");
    const nextAfterTitle = (view, name, tag) => view.getByRole("table")
        .getByText(name, { exact: true }).locator("xpath=following-sibling::*[1][self::" + tag + "]");

    await expect(nextAfterTitle(page, "QA Engineering Diploma", "p")).toHaveText("Civil Engineering");
    await expect(nextAfterTitle(page, "QA Applied Management", "p"))
        .toHaveText("Human Resources, Management, Supply Chain Logistics");
    await expect(nextAfterTitle(page, "QA Programme Without Specialization", "p")).toHaveCount(0);
    await expect(nextAfterTitle(page, "QA Programme Without Specialization", "div")).toHaveText("Level 6");

    const engineering = page.getByRole("row").filter({ hasText: "QA Engineering Diploma" });
    await expect(engineering.getByRole("cell", { name: "QA Primary Institute", exact: true })).toBeVisible();
    await expect(engineering.getByRole("cell", { name: "Invercargill", exact: true })).toBeVisible();
    await expect(engineering.getByText("Published", { exact: true })).toBeVisible();
    await page.getByRole("table").screenshot({ path: "proof/education-programs.png" });

    const admin = await openPrograms("admin", "/admin/programs");
    await expect(nextAfterTitle(admin, "QA Engineering Diploma", "p")).toHaveCount(0);
    console.log("Verified title placement, one and multiple specialization names, blank handling, case-insensitive deduplication, existing programme metadata, and unchanged Admin list.");
} finally {
    await browser.close();
}
