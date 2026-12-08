# A fresh Ubuntu 24.04 "server" in a container, as docker/test-node does it:
# real systemd (the daemon installs as a service) and its own Docker for
# deploys. Built by setup.sh, which puts the test CA beside this file.
FROM ubuntu:24.04

ENV DEBIAN_FRONTEND=noninteractive \
    container=docker

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        systemd systemd-sysv dbus curl sudo ca-certificates iproute2 git openssl python3 \
        docker.io docker-compose-v2 docker-buildx \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/* \
    && systemctl mask getty.target systemd-logind.service \
    && systemctl enable docker

# Docker inside Docker: overlay2 on its own volume (setup.sh mounts one at /var/lib/docker).
COPY daemon.json /etc/docker/daemon.json

# curl in the install command downloads the daemon from the panel, so the
# system trusts the test CA. The daemon's own HTTPS calls don't read the system
# store: the patched test build reads /etc/serveros-e2e/extra-ca.pem.
COPY ca.crt /usr/local/share/ca-certificates/serveros-e2e.crt
COPY ca.crt /etc/serveros-e2e/extra-ca.pem
RUN update-ca-certificates

STOPSIGNAL SIGRTMIN+3
CMD ["/sbin/init"]
