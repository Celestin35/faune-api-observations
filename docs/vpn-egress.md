# VPN sortant sélectif

Gluetun fournit un proxy HTTP CONNECT sur `http://vpn-proxy:8888` aux conteneurs autorisés sur `vpn-egress`. Un tunnel Proton VPN Free WireGuard dessert plusieurs projets de confiance. La stack ne publie aucun port. Le contrôle Gluetun écoute sur sa boucle locale. Le réseau partagé est réservé aux consommateurs du proxy et ne porte ni Traefik ni bases de données. Le pare-feu Gluetun protège les flux confiés au proxy. Chaque client conserve ses propres interfaces et doit appliquer le proxy explicitement aux flux concernés.

## Déploiement dans l’ordre

1. **Créer le bridge sur le serveur de destination** depuis une session d’administration du VPS.

   ```sh
   docker network inspect vpn-egress >/dev/null 2>&1 || docker network create --driver bridge vpn-egress
   docker network inspect --format 'driver={{.Driver}} internal={{.Internal}} ipv6={{.EnableIPv6}}' vpn-egress
   ```

   Attendu `driver=bridge internal=false ipv6=false`. Vérifier aussi `docker compose version` sur le serveur, avec Compose 2.33.1 ou ultérieur pour `gw_priority`. Gluetun utilise ce bridge pour joindre le point d’accès Proton. Si un réseau de ce nom existe avec d’autres paramètres, vérifier qui l’utilise avant toute modification.

2. **Créer le service dans Coolify**, sur le même serveur Docker que l’application. Créer une ressource **Docker Compose Empty**, y coller [deploy/compose.vpn.yml](../deploy/compose.vpn.yml) et enregistrer. Laisser le domaine vide, désactiver **Connect to predefined network** pour ce service et attendre l’étape suivante avant de démarrer. L’image est épinglée sur le [tag stable v3.41.3](https://github.com/passteque/gluetun/releases/tag/v3.41.3) et son digest. Le contrôle de santé de l’image surveille le tunnel, qui se reconnecte en cas de perte. Docker relance le conteneur si son processus s’arrête. [Services Compose dans Coolify](https://coolify.io/docs/services/configuration/docker-compose)

3. **Renseigner la clé Proton sur le serveur.** Dans le compte Proton Free, générer une configuration [WireGuard](https://protonvpn.com/support/wireguard-configurations). Créer le fichier hors des répertoires Git et Coolify, puis y saisir uniquement la valeur de `PrivateKey` dans l’éditeur. Le montage en lecture seule évite de placer la clé dans les variables du conteneur ou dans le Compose. Ensuite, démarrer le service dans Coolify.

   ```sh
   sudo install -d -m 0700 /etc/vpn-egress
   sudo sh -c 'umask 077; touch /etc/vpn-egress/wireguard_private_key'
   sudo chmod 0600 /etc/vpn-egress/wireguard_private_key
   sudoedit /etc/vpn-egress/wireguard_private_key
   ```

4. **Tester Gluetun seul**, sur une destination neutre. Relever le nom de son conteneur dans Coolify et le placer dans `VPN`. Les deux IP doivent être différentes. Conserver les IP dans le terminal d’administration.

   ```sh
   docker inspect -f '{{.State.Health.Status}} {{.RestartCount}}' "$VPN"
   docker port "$VPN"
   docker run --rm --network vpn-egress curlimages/curl:8.17.0 -fsS --noproxy '*' https://api.ipify.org
   docker run --rm --network vpn-egress curlimages/curl:8.17.0 -fsS --noproxy '' --proxy http://vpn-proxy:8888 --max-time 15 https://api.ipify.org
   docker stats --no-stream "$VPN"
   ```

   Attendre `healthy`. `docker port` doit rester vide. Contrôler à nouveau la mémoire, l’état de santé et les redémarrages après plusieurs minutes avec le bot et la queue actifs. Pour éprouver le kill switch, dans un environnement de validation, bloquer temporairement l’accès du conteneur au serveur WireGuard en laissant le proxy démarré. L’appel proxifié doit échouer sans renvoyer l’IP du VPS. Vérifier aussi la reprise après restauration. Un arrêt complet de Gluetun teste séparément la réaction des clients à un proxy indisponible.

5. **Déployer l’application** avec [docker-compose.production.yml](../docker-compose.production.yml). Garder toutes les options VPN à `false`. Le bridge doit exister même à ce stade. Garder les réglages Coolify et Traefik existants pour l’application. Dans le Compose généré, contrôler que `app`, `bot`, `queue` et `scheduler` gardent le réseau applicatif et rejoignent aussi le bridge externe nommé exactement `vpn-egress`. Le bridge VPN a une priorité de passerelle inférieure au réseau applicatif. `front` et `postgres` restent sur leurs réseaux habituels. Vérifier les alias et les réseaux avec `docker network inspect vpn-egress`, notamment si Coolify transforme le Compose. Les prévisualisations utilisant ce fichier partagent aussi le bridge externe. Désactiver ces déploiements ou utiliser une définition de prévisualisation sans ce bridge si le code déployé n’est pas de confiance.

   Avant d’activer des sources, exécuter les contrôles ci-dessous. Dans les commandes, `APP` et `BOT` sont les noms des conteneurs Coolify. Le premier test utilise le même réglage Guzzle que les connecteurs et teste le proxy malgré un `NO_PROXY=*` volontaire.

   ```sh
   docker exec -e NO_PROXY='*' "$APP" php artisan tinker --execute='
   config(["biodiversity.vpn.enabled.gbif" => true]);
   $url = "https://api.ipify.org";
   $direct = Http::timeout(15)->get($url)->throw()->body();
   $via = Http::withOptions(\App\Services\Biodiversity\OutboundProxy::options("gbif"))
       ->timeout(15)->get($url)->throw()->body();
   if (!filter_var($direct, FILTER_VALIDATE_IP) || !filter_var($via, FILTER_VALIDATE_IP) || $direct === $via) {
       throw new \RuntimeException("IP de sortie inattendue");
   }
   echo "IP de sortie distinctes\n";'
   docker exec "$BOT" node -e 'fetch("http://app:8000/api/bot/jobs/next").then(({status}) => { if (status !== 401) throw Error(`HTTP ${status}`); console.log("Laravel joint sur le réseau interne"); }).catch(error => { console.error(error.message); process.exitCode = 1; })'
   ```

   Vérifier Firefox dans le conteneur du bot, avec un profil temporaire distinct du profil Faune-France.

   ```sh
   docker exec -i "$BOT" node --import tsx --input-type=module <<'JS'
   import { mkdtemp, rm } from "node:fs/promises";
   import { tmpdir } from "node:os";
   import { join } from "node:path";
   import { isIP } from "node:net";
   import { launchFirefox } from "./src/browser.ts";

   const profile = await mkdtemp(join(tmpdir(), "vpn-check-"));
   try {
     const ips = [];
     for (const enabled of ["false", "true"]) {
       process.env.VPN_FAUNE_FRANCE_ENABLED = enabled;
       const context = await launchFirefox(true, profile);
       try {
         const page = await context.newPage();
         const response = await page.goto("https://api.ipify.org", { timeout: 15000 });
         const ip = (await response?.text())?.trim();
         if (!response?.ok() || !ip || !isIP(ip)) throw Error("IP de sortie indisponible");
         ips.push(ip);
         if (enabled === "true" && await page.evaluate(() => typeof RTCPeerConnection !== "undefined")) {
           throw Error("WebRTC actif dans le profil proxifié");
         }
       } finally {
         await context.close();
       }
     }
     if (ips[0] === ips[1]) throw Error("Même IP avec et sans proxy");
     console.log("Firefox utilise deux IP de sortie distinctes");
   } finally {
     await rm(profile, { recursive: true, force: true });
   }
   JS
   ```

   En validation, répéter les tests Laravel et Firefox avec Gluetun arrêté. Le chemin direct de contrôle doit répondre, le chemin proxifié doit échouer et Laravel doit rester joignable depuis le bot. Pour vérifier le DNS, ouvrir un nom de test unique sous un domaine dont vous contrôlez le DNS et observer les requêtes sortantes du client. Seule la résolution Docker de `vpn-proxy` est nécessaire dans le client pour la navigation proxifiée. Tester une destination accessible uniquement en IPv6, comme `https://api6.ipify.org`, via le proxy IPv4. Elle doit être inaccessible. Avec Firefox, le réglage de session désactive aussi WebRTC, DNS spéculatif, DoH et HTTP/3. Le proxy transmet les connexions HTTPS sans désactiver la validation TLS.

6. **Activer progressivement** dans les variables du Compose applicatif Coolify et redéployer les conteneurs concernés. Commencer par `VPN_FAUNE_FRANCE_ENABLED=true` uniquement après validation technique et confirmation de l’autorisation d’automatiser le portail. Conserver le profil existant et utiliser un seul processus par profil, y compris pour la connexion manuelle et l’export. Le routage ne change pas les quotas ni le traitement des refus, des CAPTCHA et des validations interactives.

   | Variable | Périmètre |
   | --- | --- |
   | `VPN_PROXY_URL` | `http://vpn-proxy:8888` par défaut, URL HTTP interne sans identifiants |
   | `VPN_FAUNE_FRANCE_ENABLED` | Navigation Firefox, y compris authentification, export et connexion manuelle |
   | `VPN_GBIF_ENABLED` | GBIF dans `app` et `queue` |
   | `VPN_INATURALIST_ENABLED` | iNaturalist dans `app` et `queue` |
   | `VPN_OBIS_ENABLED` | Connecteur OBIS utilisé par les commandes manuelles |
   | `VPN_IGN_ENABLED` | Autocomplétion et altimétrie |
   | `VPN_GEO_API_ENABLED` | Enrichissement administratif |

7. **Revenir en arrière.** Si l’IP du VPS est acceptable, remettre le drapeau concerné à `false` et redéployer pour reprendre en direct. Si cette IP doit rester masquée, conserver le drapeau à `true` et suspendre les tâches ou surveillances concernées pendant la réparation. Pour restaurer le Compose précédent, redéployer la révision précédente de l’application, puis arrêter Gluetun uniquement si aucun autre projet ne l’utilise. Conserver le bridge tant que des conteneurs y sont rattachés.

## Administration depuis l’application

Au premier déploiement de cette version, appliquer les migrations Laravel avec `php artisan migrate --force` et définir `VPN_ADMIN_TOKEN_HASH` dans les variables du projet applicatif Coolify. Le projet utilise un jeton administrateur dédié à cette page. Générer un jeton aléatoire avec `openssl rand -hex 32` sur un poste de confiance, le conserver dans un gestionnaire de mots de passe et renseigner uniquement son empreinte SHA-256 dans Coolify.

```bash
read -rsp 'Jeton administrateur aléatoire : ' vpn_admin_token
printf '\n'
printf '%s' "$vpn_admin_token" | sha256sum | cut -d ' ' -f 1
unset vpn_admin_token
```

Ouvrir **Administration → Réseau et VPN** via HTTPS et saisir le jeton. L’interface le conserve en mémoire jusqu’au verrouillage ou au changement de page. Les routes Laravel refusent l’accès tant que l’empreinte est absente. Configurer le jeton et appliquer les migrations lors du même déploiement que la mise à jour des workers. Les changements effectués ensuite dans l’interface prennent effet sans redémarrage.

La page affiche le dernier test enregistré, sans sondage automatique. Le bouton autorise une requête au plus par minute vers une [destination neutre](https://developers.cloudflare.com/privacy-proxy/get-started/), via le proxy uniquement. Le pays est estimé d’après l’adresse de sortie. L’état affiché décrit la dernière sonde et ne valide pas à lui seul une coupure WireGuard.

Les réglages enregistrés remplacent les valeurs d’environnement par source. Une opération Laravel conserve son réglage à partir de sa première lecture et le worker Faune-France fixe le sien à la réservation. Les commandes autonomes du bot lancées hors du worker continuent de prendre leurs réglages dans leur environnement. Pour revenir en direct, désactiver la source dans l’interface en tenant compte de l’exposition de l’IP du VPS. Les quotas, refus et validations interactives des fournisseurs continuent de s’appliquer.

## Raccorder un autre projet

Déclarer `vpn-egress` comme réseau externe par son nom exact, garder le réseau applicatif existant, puis rattacher uniquement les clients concernés. Donner au bridge VPN une priorité de passerelle inférieure au réseau existant. Configurer explicitement `http://vpn-proxy:8888` pour les appels ou sessions retenus et reproduire les tests avec et sans proxy. L’accès repose sur la présence sur le bridge, réservé aux projets de confiance. Un client qui requiert une interdiction réseau de toute autre sortie a besoin d’une isolation supplémentaire.

En local, `php artisan test --filter OutboundProxyTest` vérifie la configuration Laravel. `TEST_FIREFOX_PROXY=1 npm --prefix bot test` lance aussi le test Firefox avec un serveur et un proxy factices locaux. Préinstaller la révision Firefox du projet via Playwright. Ces tests ne contactent aucun service naturaliste.
