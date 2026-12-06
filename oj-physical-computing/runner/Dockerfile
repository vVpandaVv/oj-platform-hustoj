FROM node:24.22.1-bookworm-slim
WORKDIR /app
USER root
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates curl && rm -rf /var/lib/apt/lists/* \
    && mkdir -p /opt/arduino \
    && case "$(uname -m)" in x86_64) cli_arch=64bit; cli_sha=a5ad085d1b02fd4010df18b1bbf20453276efe6c6e2ac323baa0cac4e96a85b4 ;; aarch64) cli_arch=ARM64; cli_sha=4aa3b383db5184f61ecb93b7f0448d91d706effc8ea6f26290fb9b1a37ab8096 ;; *) exit 1 ;; esac \
    && curl --fail --location "https://downloads.arduino.cc/arduino-cli/arduino-cli_1.2.2_Linux_${cli_arch}.tar.gz" -o /tmp/arduino-cli.tar.gz \
    && echo "${cli_sha}  /tmp/arduino-cli.tar.gz" | sha256sum -c - \
    && tar -xzf /tmp/arduino-cli.tar.gz -C /opt/arduino && rm /tmp/arduino-cli.tar.gz
COPY arduino-cli.yaml /opt/arduino/arduino-cli.yaml
RUN /opt/arduino/arduino-cli core update-index --config-file /opt/arduino/arduino-cli.yaml \
    && /opt/arduino/arduino-cli core install arduino:avr@1.8.6 --config-file /opt/arduino/arduino-cli.yaml \
    && /opt/arduino/arduino-cli lib install Servo@1.2.2 --config-file /opt/arduino/arduino-cli.yaml \
    && /opt/arduino/arduino-cli lib install SD@1.3.0 --config-file /opt/arduino/arduino-cli.yaml \
    && chmod -R a+rX /opt/arduino
COPY package.json package-lock.json ./
RUN npm ci --omit=dev --ignore-scripts --no-audit --no-fund && npm cache clean --force
COPY src ./src
RUN test -x /usr/bin/timeout && /usr/bin/timeout --version >/dev/null \
    && groupadd --gid 10001 microbit && useradd --uid 10001 --gid microbit --no-create-home --shell /usr/sbin/nologin microbit
USER 10001:10001
ENV NODE_ENV=production
# Keep a wall-clock limit inside the container even if the API launcher dies.
ENTRYPOINT ["/usr/bin/timeout", "--signal=KILL", "40s"]
CMD ["node", "--max-old-space-size=256", "src/job.mjs"]
