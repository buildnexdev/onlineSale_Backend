import { config } from './src/config.js';
import { ensureSchema } from './src/schema.js';
import { createApp } from './src/app.js';

const app = createApp();

ensureSchema()
  .then(() => {
    app.listen(config.port, () => {
      console.log(`${config.shopName} API running on http://127.0.0.1:${config.port}`);
    });
  })
  .catch((err) => {
    console.error('Database setup failed:', err.message);
    process.exit(1);
  });
