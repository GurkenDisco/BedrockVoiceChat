import assert from "node:assert/strict"
import {spawn} from "node:child_process"
import {createHash, randomBytes, randomUUID} from "node:crypto"
import {once} from "node:events"
import {mkdtemp, rm} from "node:fs/promises"
import net from "node:net"
import os from "node:os"
import path from "node:path"
import {setTimeout as sleep} from "node:timers/promises"
import test from "node:test"
import WebSocket from "ws"

const hash = bytes => createHash("sha256").update(bytes).digest("hex")
const secret = () => randomBytes(32).toString("hex")
const code = () => randomBytes(8).toString("hex")
const [a, b] = [randomUUID(), randomUUID()]
const frame = Buffer.from([0xf8, 0xff, 0xfe])

function player(name, pair, x = 0) {
  return {name, lease: randomBytes(16).toString("hex"), world: "world", x, y: 64, z: 0, yaw: 0,
    enabled: true, muted: false, deafened: false, mode: "normal", group: null, volumes: {},
    code_hash: hash(pair), code_expires: Date.now() / 1000 + 120}
}

async function localPort() {
  const sock = net.createServer()
  sock.listen(0, "127.0.0.1")
  await once(sock, "listening")
  const port = sock.address().port
  sock.close()
  return port
}

async function startLocal(t) {
  const port = await localPort()
  const tmp = await mkdtemp(path.join(os.tmpdir(), "bedrock-voice-"))
  const origin = "http://127.0.0.1:" + port
  const proc = spawn(process.execPath, ["node_modules/wrangler/bin/wrangler.js", "dev", "--local",
    "--ip", "127.0.0.1", "--port", String(port), "--inspector-port", String(await localPort()),
    "--persist-to", tmp], {env: {...process.env, WRANGLER_SEND_METRICS: "false", CI: "1"},
    stdio: ["ignore", "pipe", "pipe"]})
  let output = ""
  proc.stdout.on("data", chunk => { output = (output + chunk).slice(-4000) })
  proc.stderr.on("data", chunk => { output = (output + chunk).slice(-4000) })
  t.after(async () => {
    if (proc.exitCode === null && proc.signalCode === null) {
      const stopped = once(proc, "exit")
      proc.kill()
      await stopped
    }
    await rm(tmp, {recursive: true, force: true})
  })
  for (let i = 0; ; i++) {
    if (proc.exitCode !== null || i > 200) assert.fail("Wrangler startup failed: " + output)
    try { if ((await fetch(origin)).status === 404) break } catch {}
    await sleep(100)
  }
  return origin
}

test("two isolated installations through the Worker", {timeout: 60000}, async t => {
  const origin = process.env.VOICE_TEST_ORIGIN || await startLocal(t)
  const sockets = []
  t.after(() => { for (const s of sockets) s.terminate() })
  const tokenA = code(), tokenB = code()
  function tenant() {
    const key = secret()
    return {key, id: hash(Buffer.from(key, "hex")), boot: randomBytes(16).toString("hex"),
      players: {[a]: player("Alice", tokenA, 8), [b]: player("Bob", tokenB)}}
  }
  const first = tenant(), second = tenant()
  async function sync(s, extra = {}, credential = s.key) {
    return fetch(origin + "/v1/servers/" + s.id + "/sync", {method: "POST",
      headers: {Authorization: "Bearer " + credential, "Content-Type": "application/json"},
      body: JSON.stringify({version: 1, updated: Date.now() / 1000, ranges: {normal: 32, whisper: 8, shout: 64},
        boot: s.boot, players: s.players, ...extra})})
  }
  async function pair(s, token) {
    const ws = new WebSocket(origin.replace(/^http/, "ws") + "/v1/servers/" + s.id + "/voice",
      {headers: {Authorization: "Bearer " + token}})
    const [message] = await once(ws, "message")
    assert.equal(JSON.parse(message).type, "ready")
    sockets.push(ws)
    return ws
  }
  for (const s of [first, second]) assert.equal((await sync(s)).status, 200)
  assert.equal((await sync(first, {}, second.key)).status, 401)
  assert.equal((await sync(first, {boot: second.boot})).status, 409)
  const alice = await pair(first, tokenA), bob = await pair(first, tokenB)
  const foreign = await pair(second, tokenB)
  await assert.rejects(pair(first, tokenB), /401/)
  let foreignFrames = 0, bobFrames = 0
  foreign.on("message", () => { foreignFrames++ })
  bob.on("message", () => { bobFrames++ })
  async function verify(gain, pan) {
    const got = once(bob, "message", {signal: AbortSignal.timeout(2000)})
    alice.send(frame)
    const [packet, binary] = await got
    assert.equal(binary, true)
    assert.equal(packet.subarray(0, 16).toString("hex"), a.replaceAll("-", ""))
    assert.equal(packet.readFloatBE(16), gain)
    assert.equal(packet.readFloatBE(20), pan)
    assert.equal(packet.subarray(25, 25 + packet[24]).toString(), "Alice")
    assert.deepEqual(packet.subarray(25 + packet[24]), frame)
  }
  await verify(0.75, -1)
  const status = await (await sync(first)).json()
  assert.deepEqual(status.connected.sort(), [a, b].sort())
  assert.deepEqual(status.speaking, [a])
  first.players[a].group = "private"
  assert.equal((await sync(first)).status, 200)
  alice.send(frame)
  await sleep(90)
  assert.equal(bobFrames, 1)
  first.players[b].group = "private"
  first.players[b].world = "nether"
  first.players[b].volumes[a] = 0.5
  assert.equal((await sync(first)).status, 200)
  await verify(0.5, 0)
  assert.equal(foreignFrames, 0)
  const closed = once(bob, "close")
  bob.close()
  await closed
  await assert.rejects(pair(first, tokenB), /401/)
  const expired = once(alice, "close", {signal: AbortSignal.timeout(8000)})
  await expired
  assert.equal((await sync(first, {boot: second.boot})).status, 200)
})
