/** A valid certificate and "not passed yet" must not stand side by side. */
import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn(), showError: vi.fn() }))
for (const name of ['NcButton', 'NcEmptyContent', 'NcLoadingIcon', 'NcNoteCard', 'NcProgressBar']) {
	vi.doMock(`@nextcloud/vue/components/${name}`, () => ({ default: { name, template: '<div><slot /></div>' } }))
}
globalThis.t = (_app, text) => text
globalThis.n = (_app, s, p, c) => (c === 1 ? s : p)

const { default: CourseSummary } = await import('../../src/components/CourseSummary.vue')
const valid = (certificate) => CourseSummary.computed.hasValidCertificate.call({ certificate })

describe('CourseSummary.hasValidCertificate', () => {
	it('holds for a certificate that is neither revoked nor expired', () => {
		expect(valid({ revoked: false, expired: false })).toBe(true)
	})
	it('does not hold without one, or for a revoked or expired one', () => {
		expect([null, { revoked: true }, { expired: true }].map(valid)).toEqual([false, false, false])
	})
})
