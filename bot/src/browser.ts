import { fileURLToPath } from "node:url";
import { firefox } from "playwright";
import { PROFILE_DIR } from "./config.js";

export function launchFirefox(headless: boolean, profileDirectory = PROFILE_DIR, vpnEnabled?: boolean) {
  const enabled = (vpnEnabled?.toString() ?? process.env.VPN_FAUNE_FRANCE_ENABLED ?? "false").trim().toLowerCase();
  if (enabled === "false") {
    return firefox.launchPersistentContext(profileDirectory, { headless });
  }
  if (enabled !== "true") {
    throw new Error("VPN_FAUNE_FRANCE_ENABLED doit valoir true ou false.");
  }

  const server = (process.env.VPN_PROXY_URL ?? "http://vpn-proxy:8888").trim();
  const proxyUrl = URL.parse(server);
  if (!/^http:\/\/[a-z0-9.-]+(?::[0-9]+)?\/?$/i.test(server) || !proxyUrl || proxyUrl.port === "0") {
    throw new Error("VPN_PROXY_URL doit désigner un proxy HTTP sans identifiants.");
  }

  return firefox.launchPersistentContext(profileDirectory, {
    headless,
    proxy: { server },
    // The policy applies only to this launch and leaves persistent profile preferences intact.
    env: {
      ...process.env,
      PLAYWRIGHT_FIREFOX_POLICIES_JSON: fileURLToPath(new URL("../vpn-firefox-policies.json", import.meta.url))
    }
  });
}
