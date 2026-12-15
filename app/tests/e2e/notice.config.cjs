// Playwright config for notice.spec.js (course type "notice", WP3): runs against a throwaway
// instance, never against the docker-compose E2E stack of playwright.config.js (which ignores
// notice.spec.js).
//
//   scripts/screenshots/run.sh up                       # instance + seed (instance.env, chmod 600)
//   cd app && PERSONA_STATE=../scripts/screenshots/out/instance.env NODE_PATH=$PWD/node_modules \
//     npx playwright test -c tests/e2e/notice.config.cjs
//   scripts/screenshots/run.sh down
const { defineConfig } = require('@playwright/test')
const path = require('path')

module.exports = defineConfig({
	testDir: __dirname,
	testMatch: /notice\.spec\.js$/,
	outputDir: path.join(path.dirname(process.env.PERSONA_STATE || __dirname), 'notice-pw-results'),
	timeout: 120_000,
	retries: 0,
	workers: 1,
	fullyParallel: false,
	reporter: 'list',
	use: {
		headless: true,
		screenshot: 'only-on-failure',
		actionTimeout: 15_000,
		navigationTimeout: 30_000,
		launchOptions: {
			executablePath: process.env.E2E_CHROMIUM || '/usr/bin/chromium',
			args: ['--lang=en-GB'],
		},
	},
})
