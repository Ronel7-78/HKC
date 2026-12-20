# Manuel d'exploitation — Monitoring Prometheus / Grafana / Alertmanager

Ce manuel décrit la pile de supervision de Hot Koki Chaud et sert de modèle
pour les autres projets. La pile est locale : elle s'exécute sur le PC de
l'opérateur et supervise l'API de production sans ouvrir de port de monitoring
sur Internet.

## Architecture

```text
API Laravel /metrics (HTTPS + Bearer token)
                │ toutes les 15 secondes
                ▼
      Prometheus local :9090 ───► Alertmanager local :9093 ───► Gmail
                │
                ▼
           Grafana local :3000
```

- **Prometheus** collecte et conserve les séries pendant 30 jours.
- **Grafana** affiche le tableau de bord.
- **Alertmanager** groupe, déduplique et envoie les alertes e-mail.
- Les trois ports sont liés à `127.0.0.1` : ils ne sont pas accessibles depuis
  le réseau local ni Internet.

## Consulter les logs Laravel dans Grafana (Loki + Alloy)

Prometheus ne transporte que des valeurs numériques : un panneau `Jobs échoués`
indique un nombre mais pas la trace PHP. La pile `monitoring/logs-vps/` ajoute
Loki sur le VPS et Grafana Alloy pour lire `storage/logs/*.log`.

Loki écoute uniquement sur `127.0.0.1:3100` du VPS. Aucun port de logs n'est
ouvert sur Internet. Grafana local y accède à travers un tunnel SSH limité à la
passerelle Docker locale.

### Déployer la pile logs sur le VPS

Depuis le poste local, synchroniser uniquement la configuration :

```bash
cd "/home/mrroot/Bureau/HKC APP/hot-koki-api"
VPS_HOST="IP_OU_NOM_DU_VPS"
rsync -az --delete monitoring/logs-vps/ "root@$VPS_HOST:/opt/hkc-logs/"
```

Puis, sur le VPS :

```bash
cd /opt/hkc-logs
docker compose up -d
docker compose ps
docker compose logs --tail=100 loki alloy
curl --fail http://127.0.0.1:3100/ready
```

Le montage de logs dans `docker-compose.yml` correspond au chemin HKC :
`/var/www/hot-koki-production/source/hot-koki-api/storage/logs`. Pour un autre
projet, changer uniquement le chemin hôte situé à gauche de `:/var/log/hkc:ro`.

### Ouvrir le tunnel local

Dans un terminal qui reste ouvert :

```bash
cd "/home/mrroot/Bureau/HKC APP/hot-koki-api"
export HKC_VPS_HOST="IP_OU_NOM_DU_VPS"
bash monitoring/scripts/open-vps-loki-tunnel.sh
```

Le script lie le tunnel à la passerelle Docker, pas à `0.0.0.0`. Dans un second
terminal, redémarrer Grafana après le premier ajout de la datasource :

```bash
unset DOCKER_HOST
docker compose -f monitoring/docker-compose.yml restart grafana
```

Dans Grafana, le panneau **Logs Laravel production (Loki)** affiche les logs
récents. Dans *Explore*, sélectionner `Loki — VPS production` et rechercher :

```logql
{job="hkc-laravel",environment="production"} |= "ERROR"
```

Les logs peuvent contenir des données métier ; Grafana local et le tunnel SSH
doivent rester accessibles uniquement à l'opérateur. Ne pas ajouter de jeton,
e-mail, téléphone ou référence de paiement comme label Loki.

## Fichiers importants

| Fichier | Rôle |
|---|---|
| `monitoring/docker-compose.yml` | services Docker locaux |
| `monitoring/prometheus/prometheus.yml` | cibles collectées et Alertmanager |
| `monitoring/prometheus/rules/hkc-critical.yml` | règles d'alerte critiques |
| `monitoring/alertmanager/alertmanager.yml` | routage e-mail |
| `monitoring/grafana/provisioning/` | datasource et dashboard Grafana |
| `monitoring/secrets/` | secrets locaux, jamais versionnés |

## Prérequis

- Docker et Docker Compose fonctionnels sur le PC opérateur.
- Une API qui expose un endpoint Prometheus protégé, par exemple
  `https://api.exemple.com/metrics`.
- Le jeton de cet endpoint dans le `.env` de production :

```dotenv
METRICS_ENABLED=true
METRICS_TOKEN=un_jeton_aleatoire_long
```

- Pour l’e-mail Gmail : activer la validation en deux étapes, puis créer un
  **mot de passe d’application**. Ne jamais utiliser le mot de passe Gmail
  principal et ne jamais le copier dans Git.

## Première installation

Depuis la racine du projet :

```bash
cd "/chemin/vers/hot-koki-api"
mkdir -p monitoring/secrets
chmod 700 monitoring/secrets
```

### Jeton Prometheus

Créer un jeton pour un nouveau projet :

```bash
umask 077
openssl rand -hex 32 > monitoring/secrets/metrics-token
```

Copier **la même valeur** dans le `.env` de production. Si le jeton de
production existe déjà, le récupérer sans l'afficher dans le terminal local :

```bash
VPS_HOST="IP_OU_NOM_DU_VPS"
umask 077
ssh "root@$VPS_HOST" \
  'sed -n "s/^METRICS_TOKEN=//p" /var/www/hot-koki-production/source/hot-koki-api/.env | tail -n1' \
  > monitoring/secrets/metrics-token
```

### Mot de passe d'application Gmail

Dans le compte `ronellando447@gmail.com`, activer la validation en deux étapes,
puis ouvrir <https://myaccount.google.com/apppasswords>. Créer un mot de passe
d'application nommé par exemple `HKC Alertmanager`.

Le saisir sans l’afficher ni le laisser dans l’historique shell :

```bash
read -rsp "Mot de passe d'application Gmail : " HKC_GMAIL_APP_PASSWORD
printf '%s' "$HKC_GMAIL_APP_PASSWORD" > monitoring/secrets/alertmanager-gmail-app-password
unset HKC_GMAIL_APP_PASSWORD
chmod 600 monitoring/secrets/alertmanager-gmail-app-password
```

Prometheus et Alertmanager tournent sous l'utilisateur Docker `nobody` (UID
65534). Donner uniquement à cet utilisateur le droit de lecture des secrets :

```bash
setfacl -m u:65534:rx monitoring/secrets
setfacl -m u:65534:r monitoring/secrets/metrics-token
setfacl -m u:65534:r monitoring/secrets/alertmanager-gmail-app-password
```

Vérifier sans afficher les secrets :

```bash
stat -c 'mode=%a file=%n' monitoring/secrets monitoring/secrets/*
getfacl -p monitoring/secrets monitoring/secrets/*
```

## Démarrer et vérifier la pile

```bash
unset DOCKER_HOST
docker compose -f monitoring/docker-compose.yml up -d
docker compose -f monitoring/docker-compose.yml ps
```

Interfaces locales :

- Grafana : <http://127.0.0.1:3000>
- Prometheus : <http://127.0.0.1:9090>
- Alertmanager : <http://127.0.0.1:9093>

Vérifier que la cible API est saine :

```bash
curl -s http://127.0.0.1:9090/api/v1/targets
```

La cible `hot-koki-api` doit contenir `"health":"up"` et `"lastError":""`.

Vérifier les règles et les services :

```bash
docker compose -f monitoring/docker-compose.yml exec prometheus \
  promtool check config /etc/prometheus/prometheus.yml
docker compose -f monitoring/docker-compose.yml exec prometheus \
  promtool check rules /etc/prometheus/rules/hkc-critical.yml
docker compose -f monitoring/docker-compose.yml exec alertmanager \
  amtool check-config /etc/alertmanager/alertmanager.yml
```

## Alertes activées

| Alerte | Déclenchement | Niveau | Action immédiate |
|---|---:|---|---|
| `HotKokiApiDown` | API non joignable 2 min | Critique | vérifier DNS, TLS, Nginx et application |
| `HotKokiDatabaseUnavailable` | test DB échoue 1 min | Critique | vérifier MySQL, disque et connexions |
| `HotKokiRedisUnavailable` | test Redis échoue 2 min | Critique | vérifier Redis et les conteneurs/services |
| `HotKokiFailedJobsDetected` | au moins un job échoué 2 min | Critique | consulter puis traiter `failed_jobs` |
| `HotKokiQueueBacklogCritical` | plus de 100 jobs pendant 10 min | Critique | vérifier worker, Redis et débit de traitement |
| `HotKokiPendingPaymentsCritical` | plus de 20 paiements actifs pendant 30 min | Critique | vérifier CamPay/webhooks et les paiements concernés |
| `HotKokiAlertmanagerDown` | Alertmanager absent 2 min | Critique | relancer Alertmanager ; les alertes e-mail sont alors suspendues |

Les seuils `100` jobs et `20` paiements sont volontairement prudents. Les
ajuster après deux à quatre semaines d'utilisation réelle : le bon seuil est
un niveau anormal pour le projet, pas une valeur universelle.

Chaque e-mail contient un état `firing` ou `resolved`. Une résolution est
envoyée automatiquement. Les alertes sont groupées et répétées au maximum
toutes les 4 heures afin d’éviter le spam.

## Tester l'envoi e-mail

Après avoir enregistré le mot de passe d’application, envoyer une alerte de
test à Alertmanager :

```bash
STARTS_AT="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
ENDS_AT="$(date -u -d '+1 hour' +%Y-%m-%dT%H:%M:%SZ)"
curl -X POST http://127.0.0.1:9093/api/v2/alerts \
  -H 'Content-Type: application/json' \
  --data "[{
    "labels": {"alertname":"HKCTestEmail","severity":"critical","service":"monitoring","instance":"local"},
    "annotations": {"summary":"Test e-mail HKC","description":"Si vous lisez ce message, Alertmanager fonctionne."},
    "startsAt":"$STARTS_AT",
    "endsAt":"$ENDS_AT"
  }]"
```

Pour voir les alertes reçues :

```bash
curl -s http://127.0.0.1:9093/api/v2/alerts
```

## Commandes d'exploitation quotidienne

```bash
# État des conteneurs
docker compose -f monitoring/docker-compose.yml ps

# Journaux récents
docker compose -f monitoring/docker-compose.yml logs --tail=100 prometheus
docker compose -f monitoring/docker-compose.yml logs --tail=100 alertmanager
docker compose -f monitoring/docker-compose.yml logs --tail=100 grafana

# Redémarrer une seule brique
docker compose -f monitoring/docker-compose.yml restart prometheus
docker compose -f monitoring/docker-compose.yml restart alertmanager
docker compose -f monitoring/docker-compose.yml restart grafana

# Arrêter sans perdre l'historique
docker compose -f monitoring/docker-compose.yml down

# DANGER : supprimer l'historique Prometheus, Grafana et Alertmanager
docker compose -f monitoring/docker-compose.yml down -v
```

## Modifier une règle ou une configuration

1. Modifier le fichier dans `monitoring/prometheus/rules/` ou
   `monitoring/alertmanager/`.
2. Valider la syntaxe avec `promtool` ou `amtool`.
3. Redémarrer seulement le service concerné.
4. Vérifier `http://127.0.0.1:9090/alerts` et les logs.

```bash
docker compose -f monitoring/docker-compose.yml restart prometheus
docker compose -f monitoring/docker-compose.yml restart alertmanager
```

Ne jamais modifier les secrets dans un fichier versionné. Les fichiers de
`monitoring/secrets/` sont exclus par `.gitignore`.

## Diagnostic rapide

| Symptôme | Commande / cause probable |
|---|---|
| Grafana affiche `No data` | `curl -s http://127.0.0.1:9090/api/v1/targets` ; contrôler `health` et `lastError` |
| `permission denied` sur `metrics-token` | réappliquer les ACL UID 65534 ci-dessus |
| API répond 404 à Prometheus | jeton local différent du `.env` VPS ou `METRICS_ENABLED=false` |
| aucun e-mail | vérifier le mot de passe d'application, les logs Alertmanager et le dossier Spam |
| Gmail répond 535 | mot de passe principal utilisé au lieu d'un mot de passe d'application, ou mot de passe révoqué |
| dashboard sans séries | vérifier le datasource Grafana `Prometheus` et redémarrer Grafana |

## Extension recommandée

Les alertes présentes reposent sur les métriques Laravel existantes. Ajouter
progressivement les briques suivantes :

1. **Node Exporter sur le VPS** : CPU, RAM, disque, réseau, charge système.
2. **cAdvisor** : mémoire, CPU et redémarrages des conteneurs Docker.
3. **Blackbox Exporter** : disponibilité HTTP, DNS et expiration TLS.
4. **Compteurs HTTP Laravel** : requêtes, 5xx, latence p95/p99 par route.
5. **Paiements événementiels** : compteurs de succès/échec par fenêtre, âge du
   plus ancien paiement en attente, échecs webhook.
6. **Firebase Crashlytics** : crashes et crash-free users Android/iOS.
7. **Sauvegardes DB** : date, taille et succès du dernier backup, avec alerte
   si aucune sauvegarde n'est disponible depuis 24 heures.

Avant d'ajouter une alerte métier, vérifier que la métrique décrit une valeur
instantanée ou un compteur adapté. Une jauge cumulative, par exemple le nombre
total historique de paiements échoués, ne doit pas déclencher seule une alerte
de taux d'échec : elle finirait par déclencher définitivement.

## Réutilisation pour un autre projet

1. Copier le dossier `monitoring/`.
2. Changer le nom des conteneurs, du dashboard et des préfixes de métriques.
3. Changer l'URL cible dans `prometheus.yml`.
4. Créer un nouveau jeton long et le poser côté API et dans
   `monitoring/secrets/metrics-token`.
5. Créer un expéditeur/compte e-mail dédié si possible.
6. Ajuster les seuils aux volumes réels du nouveau projet.
7. Tester une alerte volontaire avant toute mise en production.
8. Sauvegarder les fichiers de configuration, jamais les secrets.
