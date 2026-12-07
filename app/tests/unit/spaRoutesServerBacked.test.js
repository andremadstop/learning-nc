import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

import router from '../../src/router/index.js'

const APP = join(dirname(fileURLToPath(import.meta.url)), '..', '..')
const routesPhp = readFileSync(join(APP, 'appinfo/routes.php'), 'utf8')

// A full page load (or browser refresh) of a Vue-router path hits the server first.
// Without a page#index route behind it, Nextcloud answers 404 (/tutor did).
describe('every SPA path has a server-side page#index route', () => {
	const serverUrls = [...routesPhp.matchAll(/\[[^\]]*?['"]name['"]\s*=>\s*['"]page#index['"][^\]]*?\]/g)]
		.map((m) => /['"]url['"]\s*=>\s*['"]([^'"]+)['"]/.exec(m[0])?.[1])
		.filter(Boolean)

	const spaPaths = router.options.routes
		.map((route) => route.path)
		.filter((path) => !path.includes('*'))

	it('finds the server routes', () => {
		expect(serverUrls).toContain('/')
	})

	for (const path of spaPaths) {
		it(`serves ${path} on a full page load`, () => {
			const base = '/' + path.split('/')[1]
			expect(serverUrls, `routes.php lacks page#index for ${path}`).toContain(base)
		})
	}
})
