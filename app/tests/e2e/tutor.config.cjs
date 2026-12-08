// Playwright config for tutor.spec.js (S18): runs against a throwaway instance with AI on, never
// against the docker-compose E2E stack of playwright.config.js (which ignores tutor.spec.js).
//
//   PERSONA_OUT=<dir> GAMIFICATION=on scripts/persona-sweep/run.sh up      # instance + seed
//   cd app && PERSONA_STATE=<dir>/instance.env NODE_PATH=$PWD/node_modules \
//     npx playwright test -c tests/e2e/tutor.config.cjs
//   PERSONA_OUT=<dir> scripts/persona-sweep/run.sh down
const { defineConfig } = require('@playwright/test')
const path = require('path')

module.exports = defineConfig({
	testDir: __dirname,
	testMatch: /tutor\.spec\.js$/,
	outputDir: path.join(path.dirname(process.env.PERSONA_STATE || __dirname), 'tutor-pw-results'),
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
