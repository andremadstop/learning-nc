// Minimal E2E setup for Learning app exam flows.
const { defineConfig } = require('@playwright/test')
const path = require('path')

const defaultBaseURL = process.env.E2E_BASE_URL || 'http://localhost:8080/apps/learning'
process.env.E2E_BASE_URL = defaultBaseURL

module.exports = defineConfig({
  testDir: './tests/e2e',
  timeout: 60_000,
  retries: 1,
  fullyParallel: false,
  reporter: process.env.CI ? [['github'], ['html', { open: 'never' }]] : 'list',
  use: {
    baseURL: defaultBaseURL,
    headless: true,
    ignoreHTTPSErrors: true,
  },
  projects: [
    {
      name: 'setup',
      testMatch: /auth\.setup\.js/,
    },
    {
      name: 'chromium',
      dependencies: ['setup'],
      // public-verify is logged-OUT: exclude it here so it never pulls in the admin auth setup.
      // tutor.spec.js needs an AI-on instance with learners: it has its own tests/e2e/tutor.config.cjs.
      // notice.spec.js runs against a throwaway instance with its own config (notice.config.cjs).
      testIgnore: [/auth\.setup\.js/, /public-verify\.spec\.js/, /tutor\.spec\.js/, /notice\.spec\.js/],
      use: { storageState: path.join(__dirname, 'tests/e2e/.auth/admin.json') },
    },
    {
      // Logged-out public verify route — NO setup dependency, NO storageState (anonymous visitor).
      name: 'public-verify',
      testMatch: /public-verify\.spec\.js/,
      use: { storageState: { cookies: [], origins: [] } },
    },
  ],
})
