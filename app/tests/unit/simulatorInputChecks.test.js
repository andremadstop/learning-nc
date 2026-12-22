/**
 * Tester findings 213 and 214: the network simulators calculated with whatever was typed. NAT
 * reported success for the source "???", the firewall allowed a packet from "keine-ip", routing
 * showed the default route for "ungültig" and turned the mask /24 into /0, the port scanner
 * scanned an empty address, and the VLAN tab said "Routing möglich" for the gateway "unbrauchbar".
 * Now the input is checked first: a message at the field, no calculation, no old result.
 */
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'

const { stub, slotStub } = vi.hoisted(() => ({
	stub: (name) => ({ default: { name, render: () => null } }),
	slotStub: (name) => ({ default: { name, render() { return this.$slots.default?.() } } }),
}))
vi.mock('@nextcloud/vue/components/NcEmptyContent', () => stub('NcEmptyContent'))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => slotStub('NcNoteCard'))
vi.mock('../../src/components/PracticumRunner.vue', () => stub('PracticumRunner'))

globalThis.t = (app, text, vars) => (vars ? text.replace(/\{(\w+)\}/g, (m, k) => (k in vars ? vars[k] : m)) : text)

import FirewallBuilder from '../../src/components/FirewallBuilder.vue'
import NatTable from '../../src/components/NatTable.vue'
import PortScanner from '../../src/components/PortScanner.vue'
import RoutingTable from '../../src/components/RoutingTable.vue'
import SubnetCalculator from '../../src/components/SubnetCalculator.vue'
import firewallScenarios from '../../data/firewall_scenarios.json'
import natScenarios from '../../data/nat_scenarios.json'
import routingScenarios from '../../data/routing_scenarios.json'
import { evaluatePacket, isIpInCidr } from '../../src/utils/firewallEngine.js'
import { findHairpinTranslation, simulateNat } from '../../src/utils/natEngine.js'
import { buildRoutingDecision, maskToPrefix } from '../../src/utils/routingEngine.js'
import { isHostInNetwork, isIpv4, isIpv4OrCidr, isPort, isPortExpression, parseInput, parseMask } from '../../src/utils/subnetMath.js'
import { calculateSubinterfaces, canRoute, findVlanAddressIssues } from '../../src/utils/vlanSimulator.js'

const BAD_IPS = ['', '???', 'quatsch', 'keine-ip', '999.999.999.999', '10.0.0', '10.0.0.1.1', '10.0.0.', '010.0.0.1', '1e1.0.0.1', null, undefined]

let app = null
let host = null

function mount(component) {
	host = document.createElement('div')
	document.body.appendChild(host)
	let vm = null
	const results = []
	app = createApp({ render: () => h(component, { ref: (r) => { vm = r }, onResult: (r) => results.push(r) }) })
	app.config.globalProperties.t = globalThis.t
	app.mount(host)
	return { vm, results }
}

const errorTexts = () => [...host.querySelectorAll('.sim-tool__field-error, .vlan-field-error')].map((e) => e.textContent)

afterEach(() => {
	vi.useRealTimers()
	app?.unmount()
	app = null
	host?.remove()
})

describe('strict checks', () => {
	it.each(BAD_IPS)('rejects the address %s', (ip) => {
		expect(isIpv4(ip)).toBe(false)
	})

	it('accepts addresses, masks, ports and rule expressions', () => {
		expect(['0.0.0.0', '10.10.40.1', ' 255.255.255.255 '].every(isIpv4)).toBe(true)
		expect(['255.255.255.0', '/24', '/0', '0.0.0.0', '/32'].map(parseMask)).toEqual([24, 24, 0, 0, 32])
		expect([1, '443', 65535].every(isPort)).toBe(true)
		expect(['', 'any', 'ANY', '22', '80,443', '80, 443', '1000-2000'].every(isPortExpression)).toBe(true)
		expect(['10.0.0.1', '10.0.0.0/8', '0.0.0.0/0'].every(isIpv4OrCidr)).toBe(true)
	})

	it('rejects masks with gaps, impossible prefixes, ports and rule expressions', () => {
		expect(['255.0.255.0', '255.255.255.1', '/33', '/', '24', '', 'x', null].map(parseMask)).toEqual(Array(8).fill(null))
		expect([0, -1, 65536, '', 'x', 1.5, null].some(isPort)).toBe(false)
		expect(['0', '80,', '2000-1000', '1-2-3', 'http'].some(isPortExpression)).toBe(false)
		expect(['any', '10.0.0.0/', '10.0.0.0/33', '10.0.0.0/8/8', 'x/8'].some(isIpv4OrCidr)).toBe(false)
		expect(parseInput('10.0.0.0/')).toBeNull()
	})

	it('knows the host addresses of a network', () => {
		const net = [10, 10, 40, 0]
		expect(isHostInNetwork('10.10.40.1', net, 24)).toBe(true)
		expect(isHostInNetwork('10.10.40.254', net, 24)).toBe(true)
		expect(['10.10.40.0', '10.10.40.255', '10.10.20.1', 'unbrauchbar'].some((ip) => isHostInNetwork(ip, net, 24))).toBe(false)
		expect(isHostInNetwork('10.10.40.0', net, 31)).toBe(true)
		expect(isHostInNetwork('10.10.40.2', net, 31)).toBe(false)
	})
})

describe('213: VLAN gateways', () => {
	const HR = { vlanId: 10, name: 'HR', subnet: '10.10.10.0/24', gateway: '10.10.10.1' }
	const DEV = { vlanId: 20, name: 'Dev', subnet: '10.10.20.0/24', gateway: '10.10.20.1' }
	const test = (patch) => ({ vlanId: 40, name: 'Test', subnet: '10.10.40.0/24', gateway: '10.10.40.1', ...patch })

	it.each([
		[{}, [], true],
		[{ gateway: 'unbrauchbar' }, ['gateway-invalid'], false],
		[{ gateway: '10.10.20.1' }, ['gateway-outside', 'gateway-duplicate'], false],
		[{ gateway: '10.10.99.1' }, ['gateway-outside'], false],
		[{ gateway: '10.10.40.255' }, ['gateway-outside'], false],
		[{ subnet: 'quatsch' }, ['subnet-invalid'], false],
		[{ subnet: '10.10.20.0/24', gateway: '10.10.20.1' }, ['gateway-duplicate'], false],
	])('%j', (patch, issues, routable) => {
		const vlans = [HR, DEV, test(patch)]
		expect(findVlanAddressIssues(vlans)[2]).toEqual(issues)
		const config = { subinterfaces: calculateSubinterfaces(vlans) }
		expect(canRoute(HR, vlans[2], config)).toBe(routable)
		if (patch.subnet !== '10.10.20.0/24') expect(canRoute(HR, DEV, config)).toBe(true)
	})

	it('the tab shows the message at the field and blocks the routing', async () => {
		const { vm } = mount(SubnetCalculator)
		vm.activeTab = 'vlan'
		vm.addVlanEntry()
		await nextTick()
		expect(errorTexts(), 'an empty new row is no error').toEqual([])

		Object.assign(vm.vlanEntries[3], test({ gateway: 'unbrauchbar' }))
		await nextTick()
		expect(errorTexts()).toEqual(['Das Gateway ist keine gültige IPv4-Adresse.'])
		const checks = () => [...host.querySelectorAll('.vlan-route-checks__item')].filter((e) => e.textContent.includes('Test')).map((e) => e.querySelector('strong').textContent.trim())
		expect(checks()).toEqual(Array(3).fill('Routing blockiert'))

		vm.vlanEntries[3].gateway = '10.10.40.1'
		await nextTick()
		expect(errorTexts()).toEqual([])
		expect(checks()).toEqual(Array(3).fill('Routing möglich'))
	})
})

describe('214: invalid input gives a message instead of a result', () => {
	it.each(BAD_IPS)('engines: %s matches no rule, no route and gets no translation', (ip) => {
		expect(isIpInCidr(ip, 'any')).toBe(false)
		expect(simulateNat({ sourceIp: ip, destinationIp: '198.51.100.1' }, { type: 'pat' }).status).toBe('invalid-packet')
		expect(buildRoutingDecision([{ destination: '0.0.0.0', mask: '0.0.0.0' }], ip).status).toBe('unreachable')
	})

	it('routing engine: a mask with gaps matches nothing', () => {
		expect(maskToPrefix('255.0.255.0')).toBeNull()
		expect(buildRoutingDecision([{ destination: '10.0.0.0', mask: '255.0.255.0' }], '10.0.0.1').bestRoute).toBeNull()
	})

	it('NAT', async () => {
		const { vm, results } = mount(NatTable)
		vm.simulateCurrent()
		await nextTick()
		expect(vm.translation.status).toBe('translated')
		vm.packet.sourceIp = '???'
		vm.packet.destinationPort = ''
		vm.simulateCurrent()
		await nextTick()
		expect(vm.translation).toBeNull()
		expect(host.querySelector('.sim-tool__table')).toBeNull()
		expect(errorTexts()).toHaveLength(2)
		expect(host.querySelectorAll('[aria-invalid="true"]')).toHaveLength(2)
		expect(results).toHaveLength(1)
	})

	it('firewall', async () => {
		const { vm, results } = mount(FirewallBuilder)
		vm.evaluateCurrentPacket()
		expect(vm.result.action).toBe('allow')
		vm.packet.srcIp = 'keine-ip'
		vm.evaluateCurrentPacket()
		await nextTick()
		expect(vm.result).toBeNull()
		expect(errorTexts()).toHaveLength(1)
		vm.packet.srcIp = '10.0.1.25'
		vm.rules[0].dstIp = '172.16.0.10/99'
		vm.rules[0].dstPort = 'http'
		vm.evaluateCurrentPacket()
		await nextTick()
		expect(errorTexts()).toHaveLength(2)
		expect(results).toHaveLength(1)
		// ICMP has no ports: 0 or an empty field is fine there.
		vm.rules[0].dstIp = 'any'
		vm.rules[0].dstPort = 'any'
		Object.assign(vm.packet, { protocol: 'icmp', srcPort: 0, dstPort: '' })
		vm.evaluateCurrentPacket()
		expect(vm.result.action).toBe('deny')
	})

	it('a new firewall rule does not inherit the message of a removed one', async () => {
		const { vm } = mount(FirewallBuilder)
		const count = vm.rules.length
		vm.addRule()
		vm.rules[count].srcIp = 'quatsch'
		vm.evaluateCurrentPacket()
		await nextTick()
		expect(errorTexts()).toHaveLength(1)
		vm.removeRule(count)
		vm.addRule()
		await nextTick()
		expect(errorTexts()).toHaveLength(0)
	})

	it('routing takes /24 as a mask and refuses bad values', async () => {
		const { vm, results } = mount(RoutingTable)
		vm.routes[0].mask = '/24'
		vm.runLookup()
		await nextTick()
		expect(vm.decision.bestRoute).toMatchObject({ destination: '192.168.10.0', prefix: 24 })
		expect(host.querySelectorAll('.sim-tool__row--matched')).toHaveLength(1)

		vm.destinationIp = 'ungültig'
		vm.routes[0].mask = '255.0.255.0'
		vm.routes[1].destination = ''
		vm.routes[1].gateway = 'quatsch'
		vm.runLookup()
		await nextTick()
		expect(vm.decision).toBeNull()
		expect(errorTexts()).toHaveLength(4)
		expect(results).toHaveLength(1)
	})

	it('port scanner stops a running scan as well', async () => {
		vi.useFakeTimers()
		const { vm, results } = mount(PortScanner)
		vm.startScan()
		vi.advanceTimersByTime(300)
		vm.ipAddress = 'keine-ip'
		vm.startScan()
		await nextTick()
		vi.advanceTimersByTime(60000)
		expect(vm.scanResult).toBeNull()
		expect(vm.isScanning).toBe(false)
		expect(errorTexts()).toHaveLength(1)
		expect(results).toEqual([])
		vm.ipAddress = '192.168.1.50'
		vm.startScan()
		vi.advanceTimersByTime(60000)
		expect(results).toHaveLength(1)
	})
})

describe('the shipped exercises stay solvable', () => {
	it.each(firewallScenarios.map((s) => [s.id, s]))('firewall %s', (id, s) => {
		const { vm } = mount(FirewallBuilder)
		vm.loadScenario(s)
		expect(vm.inputErrors()).toEqual({})
		expect(evaluatePacket(s.rules, s.packet).action).toBe(s.answer)
	})

	it.each(routingScenarios.map((s) => [s.id, s]))('routing %s', (id, s) => {
		const { vm } = mount(RoutingTable)
		vm.routes = s.routes.map((r) => ({ ...r }))
		vm.destinationIp = s.destinationIp
		expect(vm.lookupErrors()).toEqual({})
		const decision = buildRoutingDecision(s.routes, s.destinationIp)
		if (id === 'routing-loop') expect(decision.bestRoute.gateway).toBe('10.0.30.1')
		else expect(decision.bestRoute?.gateway ?? 'unreachable').toBe(s.answer)
	})

	it.each(natScenarios.map((s) => [s.id, s]))('nat %s', (id, s) => {
		const { vm } = mount(NatTable)
		vm.packet = { ...s.packet }
		expect(vm.packetErrors()).toEqual({})
		const status = { 'dynamic-pool-full': 'pool-exhausted', hairpin: 'no-mapping' }[id] || 'translated'
		expect(simulateNat(s.packet, s.config).status).toBe(status)
		if (id === 'hairpin') expect(findHairpinTranslation(s.packet, s.config.mappings).destinationIp).toBe(s.answer)
	})
})
