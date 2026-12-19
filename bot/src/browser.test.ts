import assert from "node:assert/strict";
import { once } from "node:events";
import { mkdtemp, rm } from "node:fs/promises";
import { createServer } from "node:http";
import type { AddressInfo } from "node:net";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { test } from "node:test";
import { LaravelBotApi } from "./api-client.js";
import { launchFirefox } from "./browser.js";

test("Firefox refuses invalid VPN configuration before opening the profile", async (t) => {
  const oldEnabled = process.env.VPN_FAUNE_FRANCE_ENABLED;
  const oldUrl = process.env.VPN_PROXY_URL;
  t.after(() => {
    restoreEnvironment("VPN_FAUNE_FRANCE_ENABLED", oldEnabled);
    restoreEnvironment("VPN_PROXY_URL", oldUrl);
  });
  process.env.VPN_FAUNE_FRANCE_ENABLED = "true";
  process.env.VPN_PROXY_URL = "socks5://vpn-proxy:1080";
  assert.throws(() => launchFirefox(true), /VPN_PROXY_URL/);
});

test("persistent Firefox uses the selected proxy and fails without switching to direct", { skip: process.env.TEST_FIREFOX_PROXY !== "1" }, async (t) => {
  const oldEnabled = process.env.VPN_FAUNE_FRANCE_ENABLED;
  const oldUrl = process.env.VPN_PROXY_URL;
  t.after(() => {
    restoreEnvironment("VPN_FAUNE_FRANCE_ENABLED", oldEnabled);
    restoreEnvironment("VPN_PROXY_URL", oldUrl);
  });
  const profile = await mkdtemp(join(tmpdir(), "firefox-proxy-"));
  t.after(() => rm(profile, { recursive: true, force: true }));
  const target = createServer((request, response) => {
    response.end(request.url === "/api/bot/jobs/next" ? '{"job":null}' : "direct");
  }).listen(0, "127.0.0.1");
  t.after(() => target.close());
  await once(target, "listening");
  const url = `http://127.0.0.1:${(target.address() as AddressInfo).port}/check`;
  const proxy = createServer((request, response) => {
    if (request.url === url) response.end("proxy");
    else response.writeHead(502).end();
  }).listen(0, "127.0.0.1");
  t.after(() => proxy.close());
  await once(proxy, "listening");
  process.env.VPN_PROXY_URL = `http://127.0.0.1:${(proxy.address() as AddressInfo).port}`;

  process.env.VPN_FAUNE_FRANCE_ENABLED = "false";
  const directContext = await launchFirefox(true, profile);
  try {
    const page = await directContext.newPage();
    assert.equal(await (await page.goto(url))?.text(), "direct");
  } finally {
    await directContext.close();
  }

  process.env.VPN_FAUNE_FRANCE_ENABLED = "true";
  const proxyContext = await launchFirefox(true, profile);
  try {
    const page = await proxyContext.newPage();
    assert.equal(await (await page.goto(url))?.text(), "proxy");
    assert.equal(await page.evaluate(() => typeof RTCPeerConnection), "undefined");
    const closed = once(proxy, "close");
    proxy.close();
    proxy.closeAllConnections();
    await closed;
    await assert.rejects(page.goto(url, { timeout: 5000 }));

    const api = new LaravelBotApi({ apiUrl: new URL(url).origin, token: "test", pollIntervalMs: 1000 });
    assert.equal(await api.nextJob(), null);
  } finally {
    await proxyContext.close();
  }

  process.env.VPN_FAUNE_FRANCE_ENABLED = "false";
  const restoredContext = await launchFirefox(true, profile);
  try {
    const page = await restoredContext.newPage();
    assert.equal(await (await page.goto(url))?.text(), "direct");
    assert.equal(await page.evaluate(() => typeof RTCPeerConnection), "function");
  } finally {
    await restoredContext.close();
  }
});

function restoreEnvironment(key: string, value: string | undefined) {
  if (value === undefined) delete process.env[key];
  else process.env[key] = value;
}
