import { defineConfig } from "@playwright/test";

const baseURL =
    process.env.APP_URL?.replace(/\/+$/, "") ||
    process.env.BASE_URL?.replace(/\/+$/, "") ||
    "http://localhost:8090";

export default defineConfig({
    testDir: "./tests",
    timeout: 90 * 1000,
    expect: { timeout: 20 * 1000 },
    outputDir: "./test-results",
    fullyParallel: false,
    workers: 1,
    retries: 0,
    reporter: [["list"]],
    use: {
        baseURL: `${baseURL}/`,
        timezoneId: "Asia/Kolkata",
        headless: true,
        screenshot: "only-on-failure",
        trace: "retain-on-failure",
        actionTimeout: 20 * 1000,
        navigationTimeout: 30 * 1000,
    },
    projects: [
        {
            name: "desktop",
            use: {
                browserName: "chromium",
                viewport: { width: 1280, height: 800 },
            },
        },
        {
            name: "mobile",
            use: {
                browserName: "chromium",
                viewport: { width: 390, height: 844 },
                isMobile: true,
                hasTouch: true,
            },
        },
    ],
});
