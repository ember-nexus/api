#!/bin/sh
# Creates the files which the docker-compose.yml of Ember Nexus needs next to it. Existing files are kept.
# Usage: CONTACT=mailto:security@your-domain.com sh setup.sh
set -eu

CONTACT="${CONTACT:-mailto:security@your-domain.com}"
KID="${KID:-key-1}"

# shown at /.well-known/security.txt, the API does not start without it
if [ ! -f well-known-security.txt ]; then
  printf 'Contact: %s\nExpires: %s-%s-01T00:00:00.000Z\n' "$CONTACT" "$(($(date +%Y) + 1))" "$(date +%m)" > well-known-security.txt
  chmod 644 well-known-security.txt
fi

# Ed25519 key pair which signs the tokens of worker jobs
if [ ! -f "jwt/$KID.private.pem" ]; then
  mkdir -p jwt
  openssl genpkey -algorithm ed25519 -out "jwt/$KID.private.pem"
  openssl pkey -in "jwt/$KID.private.pem" -pubout -out "jwt/$KID.public.pem"
  chmod 755 jwt
  chmod 644 "jwt/$KID.public.pem"
  chmod 400 "jwt/$KID.private.pem"
  # the API runs as the user with the id 1000, which has to be able to read the private key
  if [ "$(id -u)" != 1000 ]; then
    sudo chown 1000 "jwt/$KID.private.pem"
  fi
fi

# random secrets and passwords, which Docker Compose reads from .env
if [ ! -f .env ]; then
  # databases keep the password they were first started with, new ones would lock the API out
  if [ -d volumes ]; then
    echo "Error: the folder volumes/ exists, but .env is missing. Write your current passwords into .env, see the"
    echo "installation page for its names."
    exit 1
  fi
  (
    umask 077
    for name in APP_SECRET NEO4J_PASSWORD MONGO_PASSWORD REDIS_PASSWORD RABBITMQ_PASSWORD S3_SECRET_KEY; do
      printf '%s=%s\n' "$name" "$(openssl rand -hex 24)"
    done > .env
  )
fi

# Elasticsearch runs as the user with the id 1000 and can't write to a folder which Docker creates for it
if [ ! -d volumes/elasticsearch ]; then
  mkdir -p volumes/elasticsearch
  if [ "$(id -u)" != 1000 ]; then
    sudo chown 1000 volumes/elasticsearch
  fi
fi

# configuration of the API, add further settings to this file
if [ ! -f ember_nexus.yaml ]; then
  printf 'ember_nexus:\n  jwt:\n    signingKid: %s\n' "$KID" > ember_nexus.yaml
  chmod 644 ember_nexus.yaml
# a value which is missing, empty or null means that no key signs
elif ! grep -E '^[[:space:]]*signingKid:[[:space:]]*[^[:space:]#]' ember_nexus.yaml |
  grep -qvE "signingKid:[[:space:]]*(null|Null|NULL|~|''|\"\")[[:space:]]*(#.*)?$"; then
  printf 'ember_nexus.yaml was kept. For workers, set ember_nexus.jwt.signingKid in it to %s\n' "$KID"
fi
