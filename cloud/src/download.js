const filename = "BedrockVoiceChat.phar"
const releasesPath = "/GurkenDisco/BedrockVoiceChat/releases/"
const latest = "https://github.com" + releasesPath + "latest/download/" + filename

function trusted(url) {
  if (url.protocol !== "https:" || url.username || url.password || url.port) return false
  if (url.hostname === "github.com") return url.pathname.startsWith(releasesPath)
  return url.hostname === "release-assets.githubusercontent.com" || url.hostname === "objects.githubusercontent.com"
}

async function latestRelease(method) {
  let url = new URL(latest)
  const signal = AbortSignal.timeout(5000)
  for (let hop = 0; hop < 5 && trusted(url); hop++) {
    const response = await fetch(url, {
      method, redirect: "manual", signal,
      headers: {"User-Agent": "BedrockVoiceChat-Download", Accept: "application/octet-stream"}
    })
    if (response.status === 200 && !response.headers.get("Content-Type")?.includes("text/html")) return response
    await response.body?.cancel()
    const location = response.headers.get("Location")
    if (![301, 302, 303, 307, 308].includes(response.status) || !location) break
    url = new URL(location, url)
  }
  return null
}

export async function download(request, assets) {
  let asset = null
  try {
    asset = await latestRelease(request.method)
  } catch {
    // GitHub can be unreachable while the bundled release is still available.
  }
  const source = asset ? "github" : "bundled"
  if (!asset) {
    const url = new URL("/downloads/" + filename, request.url)
    asset = await assets.fetch(new Request(url, {method: request.method}))
  }
  if (asset.status !== 200) return asset
  const headers = new Headers({
    "Content-Type": "application/octet-stream", "Content-Disposition": 'attachment; filename="' + filename + '"',
    "X-Content-Type-Options": "nosniff", "X-Download-Source": source, "Cache-Control": "no-cache"
  })
  for (const key of ["Content-Length", "ETag", "Last-Modified"]) {
    if (asset.headers.has(key)) headers.set(key, asset.headers.get(key))
  }
  return new Response(request.method === "HEAD" ? null : asset.body, {headers})
}
