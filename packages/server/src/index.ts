import { createApp } from "./app.js";
import { loadConfig } from "./config.js";
const config = await loadConfig();
const server = createApp(config).listen(config.port, config.host, () =>
  console.info(
    `MoeVibe listening at ${config.origin} (${config.mode})`,
  ),
);
for (const signal of ["SIGINT", "SIGTERM"] as const)
  process.on(signal, () => server.close(() => process.exit(0)));
