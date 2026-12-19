import { chromium, expect } from "@playwright/test";

const base = "http://127.0.0.1:8010";
const browser = await chromium.launch();
try {
    const page = await browser.newPage({ viewport: { width: 1280, height: 1000 } });
    await page.goto(base + "/accommodation");
    const entry = page.getByRole("link", { name: "Help Me Find a Home" });
    await expect(entry).toBeVisible();
    await entry.click();
    await expect(page.getByRole("heading", { name: "Help Me Find a Home" })).toBeVisible();
    await page.getByLabel("What is your full name?").fill("Jamie QA Example");
    await page.getByLabel("What is your email address?").fill("jamie@example.test");
    await page.getByLabel("What is your phone number?").fill("+64 21 000 0000");
    await page.getByLabel("Hobsonville", { exact: true }).check();
    await page.getByLabel("Westgate", { exact: true }).check();
    await page.getByLabel("Other suburb or area", { exact: true }).check();
    await page.getByLabel("Please specify the other suburb or area").fill("Te Atatu");
    await page.getByLabel("What size home are you looking for?").fill("3 bedrooms");
    await page.getByLabel("How many people will live in the home?").fill("3");
    await page.getByLabel("Fully furnished", { exact: true }).check();
    await expect(page.locator("select#weekly_budget option")).toHaveText([
        "Select a weekly budget", "$200", "$300", "$400", "$500", "$600", "$700", "$800", "$900", "$1,000",
    ]);
    await page.locator("select#weekly_budget").selectOption("700");
    await page.getByLabel("What is your preferred move-in date?").fill("2027-02-15");
    await page.locator("select#stay_duration").selectOption({ label: "Long-term (12 months or more)" });
    await page.locator("#requirements").fill("One off-street car park");
    await page.screenshot({ path: "proof/home-enquiry.png", fullPage: true });
    await page.getByRole("button", { name: "Submit enquiry" }).click();
    await expect(page.getByRole("status").getByText("Your enquiry has been submitted.")).toBeVisible();

    await page.goto(base + "/portal/accommodation/leads");
    await expect(page).toHaveURL(/\/login/);
    await page.locator("input[name=email]").fill("qa-accommodation@example.test");
    await page.locator("input[name=password]").fill("qa-local-fixture-password");
    await page.locator("button[type=submit]").click();
    await expect(page).not.toHaveURL(/\/login/, { timeout: 15_000 });
    await page.goto(base + "/portal/accommodation/leads");
    await expect(page.getByRole("heading", { name: "Cold Leads", exact: true })).toBeVisible();
    await page.getByRole("link", { name: "Jamie QA Example" }).click();
    for (const value of ["jamie@example.test", "+64 21 000 0000", "Hobsonville, Westgate, Other suburb or area",
        "Te Atatu", "3 bedrooms", "Fully furnished", "NZ$700", "15 February 2027",
        "Long-term (12 months or more)", "One off-street car park", "Help Me Find a Home"]) {
        await expect(page.getByText(value, { exact: true })).toBeVisible();
    }
    await page.screenshot({ path: "proof/cold-lead-record.png", fullPage: true });
    console.log("Verified the no-listings form, successful submit, protected staff route, and saved Cold Lead in Chromium.");
} finally {
    await browser.close();
}
