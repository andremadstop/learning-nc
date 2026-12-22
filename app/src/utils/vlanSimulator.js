import { isHostInNetwork, isIpv4, parseInput } from './subnetMath.js'

const RESERVED_VLANS = new Set([1002, 1003, 1004, 1005])
const DEFAULT_ROUTER_INTERFACE = 'Gi0/0'

function normalizeVlanEntry(entry, index) {
	const vlanId = Number(entry.vlanId)
	return {
		vlanId,
		name: String(entry.name || `VLAN ${index + 1}`).trim(),
		subnet: String(entry.subnet || '').trim(),
		gateway: String(entry.gateway || '').trim(),
	}
}

function extractSubinterfaceVlanId(subinterface) {
	const parts = String(subinterface || '').split('.')
	return Number(parts[parts.length - 1])
}

export function isValidVlanId(id) {
	const vlanId = Number(id)
	return Number.isInteger(vlanId) && vlanId >= 1 && vlanId <= 4094 && !RESERVED_VLANS.has(vlanId)
}

/**
 * Address problems per VLAN entry, in the order of the entries. Empty fields are not reported
 * (a new row starts empty). Codes: subnet-invalid, gateway-invalid, gateway-outside (not a host
 * address of the VLAN's own subnet), gateway-duplicate.
 */
export function findVlanAddressIssues(entries) {
	const vlans = (entries || []).map(normalizeVlanEntry)
	const own = vlans.map((vlan) => {
		const network = parseInput(vlan.subnet)
		const issues = []
		if (vlan.subnet && !network) issues.push('subnet-invalid')
		if (vlan.gateway && !isIpv4(vlan.gateway)) issues.push('gateway-invalid')
		else if (vlan.gateway && network && !isHostInNetwork(vlan.gateway, network.ip, network.prefix)) issues.push('gateway-outside')
		return issues
	})

	// The VLAN the address belongs to keeps working; only the one that borrowed it is reported.
	return vlans.map((vlan, index) => {
		const duplicate = isIpv4(vlan.gateway)
			&& vlans.some((other, otherIndex) => otherIndex !== index && other.gateway === vlan.gateway && own[otherIndex].length === 0)
		return duplicate ? [...own[index], 'gateway-duplicate'] : own[index]
	})
}

export function calculateSubinterfaces(vlans) {
	const issues = findVlanAddressIssues(vlans)
	return (vlans || [])
		.map(normalizeVlanEntry)
		.filter((vlan, index) => isValidVlanId(vlan.vlanId) && vlan.gateway && issues[index].length === 0)
		.map((vlan) => ({
			interface: DEFAULT_ROUTER_INTERFACE,
			subinterface: `${DEFAULT_ROUTER_INTERFACE}.${vlan.vlanId}`,
			encapsulation: `dot1Q ${vlan.vlanId}`,
			ip: vlan.gateway,
		}))
}

export function createVlanSetup(entries) {
	const vlans = (entries || [])
		.map(normalizeVlanEntry)
		.filter((vlan) => vlan.name && vlan.subnet && vlan.gateway)

	const accessPorts = vlans.map((vlan, index) => ({
		portId: `Fa0/${index + 1}`,
		mode: 'access',
		accessVlan: vlan.vlanId,
	}))

	const ports = [
		...accessPorts,
		{
			portId: 'Gi0/1',
			mode: 'trunk',
			allowedVlans: vlans.map((vlan) => vlan.vlanId),
			nativeVlan: 1,
		},
	]

	return {
		vlans,
		ports,
		routerConfig: {
			interface: DEFAULT_ROUTER_INTERFACE,
			subinterfaces: calculateSubinterfaces(vlans),
		},
	}
}

export function buildFrameVisualization(port, vlanId) {
	if (!port || !port.mode) {
		return {
			tagged: false,
			vlanId: null,
			fields: ['Dest MAC', 'Src MAC', 'EthType', 'Data'],
		}
	}

	if (port.mode === 'trunk') {
		// Frames of the native VLAN cross a trunk untagged (audit #198).
		if (Number(vlanId) === Number(port.nativeVlan ?? 1)) {
			return {
				tagged: false,
				native: true,
				vlanId: Number(vlanId),
				fields: ['Dest MAC', 'Src MAC', 'EthType', 'Data'],
			}
		}
		return {
			tagged: true,
			vlanId: Number(vlanId),
			fields: ['Dest MAC', 'Src MAC', '802.1Q Tag', 'EthType', 'Data'],
		}
	}

	return {
		tagged: false,
		vlanId: null,
		fields: ['Dest MAC', 'Src MAC', 'EthType', 'Data'],
	}
}

export function canRoute(vlanA, vlanB, routerConfig) {
	if (!vlanA || !vlanB || !isValidVlanId(vlanA.vlanId) || !isValidVlanId(vlanB.vlanId)) {
		return false
	}

	if (vlanA.vlanId === vlanB.vlanId) {
		return true
	}

	const subinterfaces = (routerConfig && routerConfig.subinterfaces) || []
	const configuredVlans = new Set(subinterfaces.map((subif) => extractSubinterfaceVlanId(subif.subinterface)))

	return configuredVlans.has(vlanA.vlanId) && configuredVlans.has(vlanB.vlanId)
}
