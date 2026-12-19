import { chromium, expect } from "@playwright/test";
const browser = await chromium.launch();
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    const open = async (slug, title) => {
        const response = await page.goto("http://127.0.0.1:8020/program-details/" + slug);
        expect(response.status()).toBe(200);
        await expect(page.getByRole("heading", { name: title, exact: true })).toBeVisible();
        return page.locator("h1").filter({ hasText: title });
    };
    const multiTitle = await open("qa-specializations-all", "QA Bachelor of Applied Management");
    await expect(multiTitle.locator("xpath=following-sibling::*[1][self::p]")).toHaveText("Human Resources, Management, Strategic Management, Supply Chain Logistics");
    await expect(multiTitle.locator("xpath=following-sibling::h2")).toBeEmpty();
    const primary = page.locator("section").filter({ has: page.getByRole("heading", { name: "QA Main School", exact: true }) });
    const partner = page.locator("section").filter({ has: page.getByRole("heading", { name: "QA Partner School", exact: true }) });
    await expect(primary.locator("dt").filter({ hasText: "Specialization" }).locator("xpath=following-sibling::dd")).toHaveText("Human Resources, Management");
    await expect(partner.locator("dt").filter({ hasText: "Specialization" }).locator("xpath=following-sibling::dd")).toHaveText("management; Strategic Management, Supply Chain Logistics");
    await multiTitle.locator("xpath=../..").screenshot({ path: "proof/summary-multiple.png" });
    await primary.locator("xpath=..").screenshot({ path: "proof/original-school-specializations.png" });

    const singleTitle = await open("qa-specializations-single", "QA Single Specialization");
    await expect(singleTitle.locator("xpath=following-sibling::*[1][self::p]")).toHaveText("Business Analytics");
    await expect(singleTitle.locator("xpath=following-sibling::*[2][self::h2]")).toHaveText("Auckland");
    await singleTitle.locator("xpath=../..").screenshot({ path: "proof/summary-one.png" });

    const noSpecializationTitle = await open("qa-specializations-none", "QA No Specialization");
    await expect(noSpecializationTitle.locator("xpath=following-sibling::p")).toHaveCount(0);
    await expect(noSpecializationTitle.locator("xpath=following-sibling::*[1][self::h2]")).toHaveText("Wellington");
    console.log("Verified distinct multi-school summary, preserved school rows, one specialization with location, and no summary when all offerings are empty.");
} finally {
    await browser.close();
}
