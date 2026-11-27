import assert from "node:assert/strict"
import test from "node:test"
import worker from "../src/worker.js"

const path = "/downloads/BedrockVoiceChat.phar"
const latest = "https://github.com/GurkenDisco/BedrockVoiceChat/releases/latest/download/BedrockVoiceChat.phar"
const allowed = {limit: () => ({success: true})}
const headers = {Authorization: "private", Cookie: "session=private"}

test("download proxies the public latest release and follows only trusted redirects", async t => {
  const tag = latest.replace("/latest/download/", "/download/v4.8.2/")
  const cdn = "https://release-assets.githubusercontent.com/github-production-release-asset/123/phar"
  const urls = []
  t.mock.method(globalThis, "fetch", async (url, options) => {
    urls.push(String(url))
    assert.equal(options.redirect, "manual")
    assert.equal(new Headers(options.headers).has("Authorization"), false)
    assert.equal(new Headers(options.headers).has("Cookie"), false)
    if (String(url) === latest) return Response.redirect(tag)
    if (String(url) === tag) return Response.redirect(cdn)
    return new Response("release data", {headers: {"Set-Cookie": "secret", "ETag": '"release"'}})
  })
  const response = await worker.fetch(new Request("https://worker.test" + path, {headers}), {DOWNLOAD_LIMIT: allowed})
  assert.deepEqual(urls, [latest, tag, cdn])
  assert.equal(response.headers.get("X-Download-Source"), "github")
  assert.equal(response.headers.get("Set-Cookie"), null)
  assert.equal(response.headers.get("ETag"), '"release"')
  assert.equal(await response.text(), "release data")
})

for (const [name, upstream] of [
  ["missing release", () => new Response(null, {status: 404})],
  ["untrusted redirect", () => Response.redirect("https://example.org/payload")],
  ["unavailable upstream", () => { throw new TypeError("offline") }]
]) {
  test("download falls back to the bundled PHAR on " + name, async t => {
    const remote = t.mock.method(globalThis, "fetch", upstream)
    const ASSETS = {fetch(req) {
      assert.equal(req.url, "https://worker.test" + path)
      assert.equal(req.headers.has("Cookie"), false)
      assert.equal(req.headers.has("Authorization"), false)
      return new Response("bundled data")
    }}
    const request = new Request("https://worker.test" + path + "?test", {headers})
    const response = await worker.fetch(request, {DOWNLOAD_LIMIT: allowed, ASSETS})
    assert.equal(remote.mock.callCount(), 1)
    assert.equal(response.headers.get("X-Download-Source"), "bundled")
    assert.equal(await response.text(), "bundled data")
  })
}

test("HEAD returns public asset metadata with no body", async t => {
  t.mock.method(globalThis, "fetch", async (_, options) => {
    assert.equal(options.method, "HEAD")
    return new Response(null, {headers: {"Content-Length": "128"}})
  })
  const response = await worker.fetch(new Request("https://worker.test" + path, {method: "HEAD"}), {DOWNLOAD_LIMIT: allowed})
  assert.equal(response.headers.get("Content-Length"), "128")
  assert.equal(response.body, null)
})
