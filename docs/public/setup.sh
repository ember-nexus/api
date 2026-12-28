#!/bin/sh
# Creates the files which the docker-compose.yml of Ember Nexus mounts into the API container. Existing files are kept.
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

# configuration of the API, add further settings to this file
if [ ! -f ember_nexus.yaml ]; then
  printf 'ember_nexus:\n  jwt:\n    signingKid: %s\n' "$KID" > ember_nexus.yaml
  chmod 644 ember_nexus.yaml
fi
