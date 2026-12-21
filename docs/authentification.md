# Comptes et isolation des données

Nuxt sert l’interface et transmet les appels `/api` au service Laravel sur le réseau Docker. Laravel utilise son garde natif de session, son middleware CSRF et le cookie `XSRF-TOKEN` repris par Nuxt dans l’en-tête `X-XSRF-TOKEN`. Le proxy de même origine permet d’utiliser ce flux sans dépendance Sanctum. La vérification de session s’applique au rendu serveur et à la navigation Nuxt. Chaque route privée vérifie la session côté Laravel. [Sessions Laravel](https://laravel.com/docs/12.x/session) · [Protection CSRF Laravel](https://laravel.com/docs/12.x/csrf)

Les mots de passe utilisent Argon2id et contiennent 15 à 128 caractères. Les sessions sont stockées et chiffrées en base. Le cookie de session est HttpOnly, SameSite=Lax et Secure en production. L’option **Rester connecté** utilise le cookie Laravel de reconnexion pendant 30 jours. La révocation supprime les sessions visées, change le jeton de reconnexion et incrémente une version qui invalide toute ancienne session enregistrée par une requête concurrente. Le changement de mot de passe et la révocation depuis **Mon compte** demandent le mot de passe actuel. [Recommandations OWASP sur l’authentification](https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html) Les mots de passe temporaires sont affichés une seule fois et doivent être remplacés avant d’accéder aux données.

La limite de connexion combine l’adresse IP, le couple IP et identifiant et l’identifiant seul. Les erreurs de connexion et les réponses d’inscription restent génériques. Les entrées `accounts.*` du journal contiennent les identifiants internes des comptes et les opérations sensibles. La validation d’un éventuel second facteur pourra s’insérer entre la vérification des identifiants et l’ouverture de la session dans `SessionController`.

## Données et traitements

- Les recherches, couvertures, surveillances, imports, tâches Faune-France et états de synchronisation ont un propriétaire. Les historiques de recherche et de surveillance héritent du propriétaire de leur ressource. La couverture locale et les statistiques du tableau de bord suivent le compte connecté.
- TAXREF, la géographie, les occurrences normalisées et leur provenance naturaliste sont stockés en commun. L’accès à une occurrence par liste, carte ou détail exige un lien créé par un import du compte, une de ses recherches ou une de ses surveillances. Un second compte peut collecter la même occurrence avec ses propres critères. Les dates techniques globales d’import et de mise à jour ne sont pas exposées dans le détail d’une observation. Les dates d’observation et les dates publiques des sources restent disponibles, comme les dates privées des historiques.
- Le bot réclame ses tâches auprès de `http://app:8000/api/bot` avec `FAUNE_FRANCE_BOT_TOKEN`. Le proxy public Nuxt ne relaie pas `/api/bot`. Le point d’entrée historique `/api/biodiversity/faune-france/occurrences` conserve son jeton `FAUNE_FRANCE_TOKEN`. Ses observations sont rattachées au premier administrateur, puis au prochain administrateur actif si ce compte est supprimé.
- Une désactivation prend effet sur les sessions et interrompt la planification de nouvelles surveillances. Les travaux déjà en file peuvent terminer. La suppression d’un compte attend la fin ou l’annulation de ses travaux en cours, puis supprime ses données privées. Les observations communes suivent les règles de rétention existantes.
- Les API métier et les réponses HTML portent `Cache-Control: private, no-store`. Les sauvegardes et fichiers d’exploitation restent dans le stockage serveur et hors de la racine publique. Il n’existe pas de route d’export ou de téléchargement privé dans cette version.

## Déploiement sur Coolify

1. Sauvegarder PostgreSQL avant le déploiement, avec le schéma et les données, puis vérifier que le fichier est lisible avec `pg_restore --list`. Conserver une copie protégée des volumes `app_storage` et `bot_data` et de la configuration Coolify. Les profils Firefox, la base et la configuration contiennent des données sensibles. Depuis le répertoire du Compose déployé, avec les variables du projet déjà chargées, un exemple de sauvegarde PostgreSQL est donné ci-dessous.

   ```bash
   umask 077
   mkdir -p storage/app/backups
   docker compose -f docker-compose.production.yml exec -T postgres \
     sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Fc' > storage/app/backups/biodiversite-avant-comptes.dump
   pg_restore --list storage/app/backups/biodiversite-avant-comptes.dump
   ```

2. Garder la valeur existante de `APP_KEY`. Pour une installation neuve, générer une valeur avec `php artisan key:generate --show` et l’enregistrer comme secret Coolify. Configurer `APP_URL` avec l’URL HTTPS publique. Affecter le domaine uniquement à `front`, sur le port interne 3000. Le Compose de production ne publie aucun port hôte pour Laravel, PostgreSQL, le VPN ou le bot. Vérifier les domaines et les ports dans le Compose généré par Coolify, et laisser le réseau prédéfini désactivé sauf besoin explicite. [Domaines Coolify](https://coolify.io/docs/core/networking/domains) · [Réseaux Compose dans Coolify](https://coolify.io/docs/docs/applications/builds/docker-compose)
3. Prévoir une fenêtre de maintenance. Suspendre les nouvelles écritures et laisser finir les imports en cours, puis arrêter le planificateur, la file et le bot pendant la migration et l’attribution des données. Depuis le terminal interactif du nouveau conteneur Laravel **app**, lancer successivement les deux commandes suivantes.

   ```bash
   php artisan migrate --force
   php artisan biodiversity:create-admin
   ```

   La commande demande le nom d’utilisateur et deux saisies masquées du mot de passe. Elle crée le premier administrateur et lui rattache les recherches, surveillances, imports, couvertures, tâches et observations historiques dans une transaction. Les identifiants métier et les relations existantes sont conservés. Une fois l’attribution terminée, la commande refuse une deuxième exécution. Elle se lance aussi depuis l’hôte avec `docker compose -f docker-compose.production.yml exec app php artisan biodiversity:create-admin` si le projet est accessible avec cette commande.
4. Redémarrer les services avec la même révision, puis rouvrir l’application. Retirer `VPN_ADMIN_TOKEN_HASH` de Coolify. Conserver les jetons Faune-France et la configuration VPN. Vérifier la connexion de l’administrateur, un détail de recherche historique, une inscription en attente avec un second compte et l’état du bot. Contrôler que les réponses HTTPS portent les attributs de cookie attendus. Avec une installation directe derrière le proxy Coolify, vérifier par les journaux de la session PostgreSQL que l’IP enregistrée correspond à l’IP cliente. Un CDN supplémentaire doit transmettre l’IP vérifiée via la configuration du proxy de confiance.
5. Pour revenir à la version mono-utilisateur, restaurer ensemble la sauvegarde et la révision précédentes pendant la maintenance. Une restauration remplace les écritures postérieures à la sauvegarde. Un simple rollback de schéma supprimerait les comptes, leurs sessions et leurs liens de propriété.

| Variable | Usage |
| --- | --- |
| `ACCOUNT_REQUIRE_APPROVAL` | `true` par défaut. `false` approuve automatiquement les futures inscriptions. Les demandes antérieures restent à approuver dans **Administration → Utilisateurs**. |
| `SESSION_LIFETIME` | Expiration de la session inactive en minutes. Valeur par défaut `120`. |
| `SESSION_SECURE_COOKIE` | Activé en production. Pour un environnement local HTTPS, renseigner `true`. |
| `NUXT_TRUST_PROXY` | `true` dans le Compose Coolify. Nuxt utilise la dernière adresse de `X-Forwarded-For` fournie par le proxy frontal et transmet une seule IP à Laravel. Garder `false` si Nuxt reçoit les requêtes directement. |
| `FAUNE_FRANCE_TOKEN`, `FAUNE_FRANCE_BOT_TOKEN` | Jetons techniques distincts pour le point d’entrée historique et le worker. |
| `APP_KEY` | Clé Laravel pour les cookies et les sessions chiffrées. La garder stable entre les déploiements. |
