import express from 'express';
import cors from 'cors';
import multer from 'multer';
import { dispatch } from './router.js';
import { HttpError, fail } from './lib.js';

const upload = multer({
  storage: multer.memoryStorage(),
  limits: { fileSize: 5 * 1024 * 1024 },
});

export function createApp() {
  const app = express();
  app.use(cors({ origin: true, credentials: true }));
  app.use(express.json({ limit: '2mb' }));
  app.use(express.urlencoded({ extended: true }));
  app.use(upload.fields([
    { name: 'image', maxCount: 1 },
    { name: 'images', maxCount: 12 },
  ]));

  app.use(async (req, res) => {
    try {
      await dispatch(req, res);
      if (!res.headersSent) fail(res, 'Not found', 404);
    } catch (e) {
      const status = e instanceof HttpError ? e.status : 500;
      if (!res.headersSent) fail(res, e.message || 'Server error', status);
    }
  });

  return app;
}
