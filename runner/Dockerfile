# Build on an owner-controlled test host. Both base arguments must use @sha256.
# No production database, config, secrets or uploads may enter this context.
ARG NODE_IMAGE
ARG BASE_IMAGE
FROM ${NODE_IMAGE} AS node
FROM ${BASE_IMAGE}
RUN apt-get update && apt-get install -y --no-install-recommends \
    python3 php-cli php-mysql php-curl php-mbstring php-xml php-zip php-gd \
    mariadb-server mariadb-client chromium ca-certificates \
    && rm -rf /var/lib/apt/lists/* /var/lib/mysql/*
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY fixture/wordpress/ /opt/wordpress/
RUN test ! -f /opt/wordpress/wp-config.php && test ! -d /opt/wordpress/wp-content/uploads
COPY prepare_fixture.py /opt/moevibe/prepare_fixture.py
RUN python3 -I /opt/moevibe/prepare_fixture.py
COPY worker.py /opt/moevibe/worker.py
COPY compiler/node_modules/ /opt/compiler/node_modules/
RUN chmod 755 /opt/compiler/node_modules/@esbuild/linux-x64/bin/esbuild
COPY build.cjs build_worker.py /opt/moevibe/
ENTRYPOINT ["/usr/bin/python3", "-I", "/opt/moevibe/worker.py"]
