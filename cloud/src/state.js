const utf8 = new TextEncoder()
const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/
const hash = /^[0-9a-f]{64}$/

function check(condition) {
  if (!condition) throw new Error("Invalid state")
}

export function unhex(s) {
  return Uint8Array.from(s.match(/../g), byte => Number.parseInt(byte, 16))
}

export async function digest(bytes) {
  const result = new Uint8Array(await crypto.subtle.digest("SHA-256", bytes))
  return Array.from(result, n => n.toString(16).padStart(2, "0")).join("")
}

export class GameState {
  constructor(data, now) {
    check(data.version === 1 && Number.isFinite(data.updated) &&
      data.updated * 1000 > now - 5000 && data.updated * 1000 <= now + 1500)
    this.updated = data.updated
    this.expires = Math.min(now, data.updated * 1000) + 5000
    this.ranges = data.ranges
    for (const mode of ["normal", "whisper", "shout"]) {
      const range = this.ranges[mode]
      check(Number.isFinite(range) && range > 0 && range <= 1024)
    }
    const records = Object.entries(data.players)
    check(records.length <= 128)
    this.players = new Map()
    this.codes = new Map()
    this.cache = new Map()
    for (const [id, p] of records) {
      check(uuid.test(id) && typeof p.name === "string" && p.name.length > 0 && p.name.length <= 64)
      check(typeof p.world === "string" && p.world.length <= 256 && /^[0-9a-f]{32}$/.test(p.lease))
      check([p.x, p.y, p.z, p.yaw].every(Number.isFinite) && ["normal", "whisper", "shout"].includes(p.mode))
      check([p.enabled, p.muted, p.deafened].every(flag => typeof flag === "boolean"))
      check(p.group == null || (typeof p.group === "string" && p.group.length <= 128))
      check(p.code_hash == null || (hash.test(p.code_hash) && Number.isFinite(p.code_expires)))
      if (!p.enabled) continue
      const volumes = Object.entries(p.volumes || {})
      check(volumes.length <= 128 && volumes.every(([key, v]) => uuid.test(key) && Number.isFinite(v) && v >= 0 && v <= 2))
      const name = utf8.encode(p.name)
      check(name.length <= 255)
      const player = {...p, id, nameBytes: name, uuidBytes: unhex(id.replaceAll("-", "")), volumes: new Map(volumes)}
      this.players.set(id, player)
      if (p.code_hash && p.code_expires * 1000 > now && p.code_expires * 1000 <= now + 125000) {
        check(!this.codes.has(p.code_hash))
        this.codes.set(p.code_hash, player)
      }
    }
  }

  routes(speaker) {
    if (this.cache.has(speaker.id)) return this.cache.get(speaker.id)
    const routes = []
    const radius = this.ranges[speaker.mode]
    for (const listener of this.players.values()) {
      if (listener.id === speaker.id || listener.deafened || listener.group !== speaker.group) continue
      let gain = listener.volumes.get(speaker.id) ?? 1
      let pan = 0
      if (!speaker.group) {
        if (listener.world !== speaker.world) continue
        const dx = speaker.x - listener.x, dz = speaker.z - listener.z
        const distance = Math.hypot(dx, speaker.y - listener.y, dz)
        if (distance >= radius) continue
        gain *= 1 - distance / radius
        const radians = listener.yaw * Math.PI / 180
        pan = distance ? -(dx * Math.cos(radians) + dz * Math.sin(radians)) / distance : 0
      }
      if (gain <= 0) continue
      const prefix = new Uint8Array(25 + speaker.nameBytes.length)
      const view = new DataView(prefix.buffer)
      prefix.set(speaker.uuidBytes)
      view.setFloat32(16, gain)
      view.setFloat32(20, Math.max(-1, Math.min(1, pan)))
      prefix[24] = speaker.nameBytes.length
      prefix.set(speaker.nameBytes, 25)
      routes.push([listener.id, prefix])
    }
    this.cache.set(speaker.id, routes)
    return routes
  }
}
