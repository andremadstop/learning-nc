import { createApp, h, nextTick, reactive } from 'vue'

/**
 * A small mount helper (the project has no @vue/test-utils): mounts a component into the document,
 * records its emitted events and offers find/findAll/text/trigger/setValue on the rendered DOM.
 */
const camelize = (s) => s.replace(/-(\w)/g, (_, c) => c.toUpperCase())

async function settle() {
	await nextTick()
	await Promise.resolve()
}

function elementWrapper(el) {
	return {
		element: el,
		exists: () => true,
		text: () => (el.textContent || '').replace(/\s+/g, ' ').trim(),
		attributes: (name) => (el.hasAttribute(name) ? el.getAttribute(name) : undefined),
		find: (sel) => findIn(el, sel),
		findAll: (sel) => [...el.querySelectorAll(sel)].map(elementWrapper),
		async trigger(type) {
			const event = type === 'click' ? new MouseEvent('click', { bubbles: true, cancelable: true }) : new Event(type, { bubbles: true, cancelable: true })
			el.dispatchEvent(event)
			await settle()
		},
		async setValue(value) {
			el.value = value
			el.dispatchEvent(new Event('input', { bubbles: true }))
			await settle()
		},
	}
}

function findIn(root, sel) {
	const el = root.querySelector(sel)
	return el ? elementWrapper(el) : { exists: () => false }
}

export function mount(component, { props = {}, globals = {} } = {}) {
	const state = reactive({ ...props })
	const events = {}
	const handlers = {}
	for (const name of component.emits || []) {
		handlers['on' + camelize(name).replace(/^./, (c) => c.toUpperCase())] = (...args) => {
			(events[name] ||= []).push(args)
		}
	}
	const host = document.createElement('div')
	document.body.appendChild(host)
	const app = createApp({ render: () => h(component, { ...state, ...handlers }) })
	// The app registers t() as a template global (main.js); some components rely on it.
	app.config.globalProperties.t = (a, text, vars) => (vars ? text.replace(/\{(\w+)\}/g, (_, k) => String(vars[k])) : text)
	Object.assign(app.config.globalProperties, globals)
	app.mount(host)
	return {
		...elementWrapper(host),
		emitted: (name) => events[name],
		setProps: async (next) => { Object.assign(state, next); await settle() },
		unmount: () => { app.unmount(); host.remove() },
	}
}

export async function flush() {
	for (let i = 0; i < 6; i += 1) {
		await new Promise((resolve) => setTimeout(resolve, 0))
		await nextTick()
	}
}
