import {GameState, digest, unhex} from "./state.js"
import {download} from "./download.js"

const route = /^\/v1\/servers\/([0-9a-f]{64})\/(sync|voice)$/
const enc = new TextEncoder()
const MAX_BODY = 768 * 1024
const reply = (text, status) => new Response(text, {status, headers: {"Cache-Control": "no-store"}})

async function limited(binding, request) {
  const key = request.headers.get("CF-Connecting-IP") || "local"
  return !(await binding.limit({key})).success
}

async function readBody(request) {
  if (!request.body || Number(request.headers.get("Content-Length")) > MAX_BODY) return null
  const reader = request.body.getReader()
  const decoder = new TextDecoder("utf-8", {fatal: true})
  let size = 0, text = ""
  while (true) {
    const {value, done} = await reader.read()
    if (done) return text + decoder.decode()
    size += value.length
    if (size > MAX_BODY) {
      await reader.cancel()
      return null
    }
    text += decoder.decode(value, {stream: true})
  }
}

export default {
  async fetch(request, env) {
    const url = new URL(request.url)
    if (url.protocol !== "https:" && !["localhost", "127.0.0.1", "[::1]"].includes(url.hostname)) {
      return reply("HTTPS required", 403)
    }
    if (url.pathname === "/downloads/BedrockVoiceChat.phar" && ["GET", "HEAD"].includes(request.method)) {
      if (await limited(env.DOWNLOAD_LIMIT, request)) return reply("Rate limit", 429)
      return download(request, env.ASSETS)
    }
    const match = route.exec(url.pathname)
    if (!match || url.search) return reply("Not found", 404)
    const [, id, kind] = match
    const auth = request.headers.get("Authorization") || ""
    if (kind === "sync") {
      if (request.method !== "POST") return reply("POST required", 405)
      if (await limited(env.SYNC_LIMIT, request)) return reply("Rate limit", 429)
      if (!/^Bearer [0-9a-f]{64}$/.test(auth) || await digest(unhex(auth.slice(7))) !== id) return reply("Unauthorized", 401)
      if (request.headers.get("Content-Type")?.split(";")[0] !== "application/json") return reply("JSON required", 415)
      let body
      try { body = await readBody(request) } catch { return reply("Invalid body", 400) }
      if (body === null) return reply("Invalid size", 413)
      return env.SERVERS.getByName(id).fetch("https://internal/sync", {method: "POST", body})
    }
    if (request.method !== "GET" || request.headers.get("Upgrade")?.toLowerCase() !== "websocket") return reply("WebSocket required", 426)
    if (await limited(env.PAIR_LIMIT, request)) return reply("Rate limit", 429)
    if (!/^Bearer [0-9a-f]{16}$/.test(auth)) return reply("Unauthorized", 401)
    return env.SERVERS.getByName(id).fetch("https://internal/voice", {headers: {
      Upgrade: "websocket", "X-Code-Hash": await digest(enc.encode(auth.slice(7)))
    }})
  }
}

class Bucket {
  constructor(rate, burst) {
    this.rate = rate
    this.burst = burst
    this.tokens = burst
    this.last = Date.now()
  }
  take(now) {
    this.tokens = Math.min(this.burst, this.tokens + Math.max(0, now - this.last) * this.rate / 1000)
    this.last = now
    if (this.tokens < 1) return false
    this.tokens--
    return true
  }
}

export class VoiceServer {
  constructor(ctx) {
    this.ctx = ctx
    this.sessions = new Map()
    this.syncBudget = new Bucket(6, 10)
    this.pairBudget = new Bucket(6, 12)
    this.sendBudget = new Bucket(3500, 350)
    this.audioBudget = new Bucket(500, 60)
    this.game = null
    this.boot = null
    this.timer = null
  }

  close(session, reason) {
    if (this.sessions.get(session.id) !== session) return
    this.sessions.delete(session.id)
    try { session.ws.close(1008, reason) } catch { /* peer already closed */ }
    if (!this.sessions.size && this.timer !== null) {
      clearInterval(this.timer)
      this.timer = null
    }
  }

  sweep(now) {
    for (const s of this.sessions.values()) {
      const player = this.game?.players.get(s.id)
      if (!player || this.game.expires <= now || player.lease !== s.lease || now - s.last > 35000) {
        this.close(s, "Session expired")
      }
    }
  }

  async fetch(request) {
    if (new URL(request.url).pathname === "/sync") {
      if (!this.syncBudget.take(Date.now())) return reply("Rate limit", 429)
      let next, boot
      try {
        const body = await request.json()
        boot = body.boot
        if (!/^[0-9a-f]{32}$/.test(boot)) return reply("Invalid boot", 400)
        next = new GameState(body, Date.now())
      } catch { return reply("Invalid state", 400) }
      const now = Date.now()
      if (this.game?.expires > now) {
        if (this.boot !== boot) return reply("Installation already active", 409)
        if (this.game.updated >= next.updated) return reply("Outdated snapshot", 412)
      }
      this.sweep(now)
      this.boot = boot
      this.game = next
      this.sweep(now)
      const connected = [...this.sessions.keys()]
      const speaking = connected.filter(id => now - this.sessions.get(id).spoke < 350)
      return Response.json({connected, speaking}, {headers: {"Cache-Control": "no-store"}})
    }
    const now = Date.now()
    if (!this.pairBudget.take(now)) return reply("Rate limit", 429)
    if (!this.game || this.game.expires <= now) return reply("Unauthorized", 401)
    const hash = request.headers.get("X-Code-Hash")
    const player = this.game.codes.get(hash)
    if (!player || player.code_expires * 1000 <= now || this.sessions.has(player.id)) return reply("Unauthorized", 401)
    const db = this.ctx.storage.sql
    db.exec("CREATE TABLE IF NOT EXISTS spent (hash TEXT PRIMARY KEY, expires INTEGER NOT NULL)")
    db.exec("DELETE FROM spent WHERE expires <= ?", now)
    const insertion = db.exec("INSERT OR IGNORE INTO spent VALUES (?,?) RETURNING hash", hash, Math.ceil(player.code_expires * 1000))
    if (!insertion.toArray().length) return reply("Unauthorized", 401)
    if (this.alarmAt == null) {
      this.alarmAt = now + 130000
      this.ctx.waitUntil(this.ctx.storage.setAlarm(this.alarmAt))
    }
    const [client, ws] = Object.values(new WebSocketPair())
    ws.binaryType = "arraybuffer"
    ws.accept()
    const session = {id: player.id, lease: player.lease, ws, last: now, spoke: 0, deafened: false, rate: new Bucket(60, 15)}
    this.sessions.set(player.id, session)
    ws.addEventListener("message", event => this.message(session, event.data))
    ws.addEventListener("close", () => this.close(session, "Disconnected"))
    ws.addEventListener("error", () => this.close(session, "Connection error"))
    if (this.timer === null) this.timer = setInterval(() => this.sweep(Date.now()), 1000)
    ws.send(JSON.stringify({type: "ready", name: player.name}))
    return new Response(null, {status: 101, webSocket: client})
  }

  async alarm() {
    const db = this.ctx.storage.sql
    db.exec("DELETE FROM spent WHERE expires <= ?", Date.now())
    const [{until}] = db.exec("SELECT MAX(expires) AS until FROM spent").toArray()
    this.alarmAt = until ? until + 1000 : null
    if (this.alarmAt !== null) await this.ctx.storage.setAlarm(this.alarmAt)
  }

  message(session, data) {
    const now = Date.now()
    if (this.sessions.get(session.id) !== session) return
    const speaker = this.game?.players.get(session.id)
    if (!speaker || this.game.expires <= now || !session.rate.take(now)) {
      this.close(session, "Expired session or rate limit")
      return
    }
    session.last = now
    if (typeof data === "string") {
      try {
        if (data.length > 128) throw new Error()
        const state = JSON.parse(data)
        if (state.type === "ping") session.ws.send('{"type":"pong"}')
        else if (state.type === "state" && typeof state.deafened === "boolean") session.deafened = state.deafened
        else throw new Error()
      } catch { this.close(session, "Invalid message") }
      return
    }
    if (!(data instanceof ArrayBuffer) || data.byteLength < 1 || data.byteLength > 512) {
      this.close(session, "Invalid audio frame")
      return
    }
    if (speaker.muted || !this.audioBudget.take(now)) return
    session.spoke = now
    for (const [id, prefix] of this.game.routes(speaker)) {
      const listener = this.sessions.get(id)
      if (!listener || listener.deafened) continue
      if (!this.sendBudget.take(now)) break
      const frame = new Uint8Array(prefix.length + data.byteLength)
      frame.set(prefix)
      frame.set(new Uint8Array(data), prefix.length)
      try { listener.ws.send(frame) } catch { this.close(listener, "Connection error") }
    }
  }
}
