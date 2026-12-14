# Monitoring local HKC

Le manuel complet (alertes e-mail, exploitation, dépannage et extension vers
d'autres projets) est disponible dans [OPERATIONS.md](OPERATIONS.md).

Cette pile démarre uniquement sur la machine locale :

- Grafana : `http://127.0.0.1:3000`
- Prometheus : `http://127.0.0.1:9090`

Les ports sont liés à `127.0.0.1`, ils ne sont donc pas accessibles depuis le réseau.

## Démarrage

```bash
cd "/chemin/vers/hot-koki-api"
docker compose -f monitoring/docker-compose.yml up -d
docker compose -f monitoring/docker-compose.yml ps
```

Avant le premier demarrage, creez le jeton local (il est ignore par Git) :

```bash
mkdir -p monitoring/secrets
chmod 700 monitoring/secrets
umask 077
openssl rand -hex 32 > monitoring/secrets/metrics-token
# Le conteneur Prometheus s'exécute sous l'utilisateur `nobody` (UID 65534).
# Cette ACL lui donne uniquement le droit de lire le secret, sans le rendre
# accessible aux autres comptes du poste.
setfacl -m u:65534:rx monitoring/secrets
setfacl -m u:65534:r monitoring/secrets/metrics-token
```

Copiez exactement cette valeur dans le `.env` du VPS, puis appliquez la
configuration Laravel :

```dotenv
METRICS_ENABLED=true
METRICS_TOKEN=la_valeur_du_fichier_metrics-token
```

L'endpoint `https://api.hotkokichaud.digital/metrics` n'est pas public : sans
jeton Bearer valide, il repond volontairement `404`.

Au premier accès Grafana, connectez-vous avec `admin` / `admin`, puis choisissez un mot de passe robuste. Ajoutez Prometheus avec l'URL `http://prometheus:9090`.

## Arrêt

```bash
docker compose -f monitoring/docker-compose.yml down
```

Les données restent dans les volumes Docker. Pour les supprimer volontairement :

```bash
docker compose -f monitoring/docker-compose.yml down -v
```

## VPS

Les exporteurs du VPS seront liés à `127.0.0.1` côté VPS et accessibles uniquement à travers un tunnel SSH. Aucun port `9100`, `9113` ou `9104` ne doit être ouvert dans le pare-feu public.

Les metriques applicatives disponibles sont : disponibilite MySQL/Redis,
comptes par role, commandes par statut, commandes creees sur 24 h, paiements
par statut et montant cumule encaisse, jobs en attente et jobs echoues. Elles
ne contiennent ni email, ni telephone, ni adresse, ni reference de paiement.
