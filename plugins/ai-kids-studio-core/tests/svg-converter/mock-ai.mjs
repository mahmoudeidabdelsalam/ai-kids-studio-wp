#!/usr/bin/env node
/**
 * Mock OpenAI-compatible server for local integration testing of the
 * WordPress AI provider. NOT part of production: this exists so the
 * plugin's provider code path can be exercised end-to-end without a
 * paid API key.
 *
 * Usage:  node scripts/mock-ai.mjs [port]   (default 4545)
 *
 * Behaviors (switch by API key):
 *   sk-test-valid       → valid JSON scene plan parsed from the prompt
 *   sk-test-invalid-json→ valid JSON wrapper, but empty scenes array
 *   sk-test-badjson     → reply is not JSON at all
 *   sk-test-500         → always HTTP 500 (retry handling)
 *   sk-test-slow        → 3s delay then valid plan
 *   anything else       → HTTP 401 (invalid key)
 */

import http from 'node:http';

const port = parseInt(process.argv[2] ?? '4545', 10);

function parsePrompt(prompt) {
  const characters = [];
  const backgrounds = [];
  let inChars = false;
  let inBgs = false;
  for (const line of prompt.split('\n')) {
    const cm = line.match(/^- id: (\d+), name: (.+?), allowed animations: (.*)$/);
    if (cm) {
      characters.push({
        id: parseInt(cm[1], 10),
        name: cm[2],
        animations: cm[3].split(', ').map((s) => s.trim()).filter((s) => s && !s.startsWith('(')),
      });
      continue;
    }
    const bm = line.match(/^- id: (\d+), name: (.+)$/);
    if (bm) {
      backgrounds.push({ id: parseInt(bm[1], 10), name: bm[2] });
    }
  }
  return { characters, backgrounds };
}

function buildScenes(prompt) {
  const { characters, backgrounds } = parsePrompt(prompt);
  if (!characters.length || !backgrounds.length) {
    return [];
  }
  const scenes = [];
  for (let i = 1; i <= 3; i++) {
    const chars = characters.slice(0, 2).map((c, j) => ({
      character_id: c.id,
      animation_id: c.animations[0] ?? 'idle',
      position: [-1.5 + j * 3, 0, 0],
      scale: 1,
    }));
    scenes.push({
      scene_number: i,
      title: `المشهد ${i}`,
      description: `وصف تجريبي للمشهد ${i} من الخطة المولدة.`,
      duration: 4 + i,
      background_id: backgrounds[i % backgrounds.length].id,
      characters: chars,
      dialogue: [{ character_id: characters[0].id, text: `مرحبا، هذا حوار المشهد ${i}.` }],
      narration: `وهذا تعليق الراوي للمشهد ${i}.`,
      camera: { type: i === 1 ? 'wide' : 'front', position: [0, 2.5, 8], target: [0, 1, 0], zoom: 1 },
      transition: i === 1 ? 'none' : 'fade',
      sfx: [],
      assets: [backgrounds[i % backgrounds.length].name, ...characters.map((c) => c.name)],
    });
  }
  return scenes;
}

const server = http.createServer((req, res) => {
  let body = '';
  req.on('data', (c) => (body += c));
  req.on('end', () => {
    if (req.url === '/health') {
      res.writeHead(200, { 'Content-Type': 'application/json' });
      return res.end(JSON.stringify({ ok: true, service: 'mock-ai' }));
    }
    if (req.url !== '/v1/chat/completions' || req.method !== 'POST') {
      res.writeHead(404, { 'Content-Type': 'application/json' });
      return res.end(JSON.stringify({ error: { message: 'not found' } }));
    }

    const auth = req.headers.authorization ?? '';
    const key = auth.replace(/^Bearer /, '');
    let payload;
    try {
      payload = JSON.parse(body);
    } catch {
      res.writeHead(400);
      return res.end('{}');
    }
    const prompt = payload.messages?.[1]?.content ?? '';
    const isTest = prompt.includes('Reply with a single JSON object');

    const usage = { prompt_tokens: 100, completion_tokens: 200, total_tokens: 300 };

    if (key === 'sk-test-500') {
      res.writeHead(500, { 'Content-Type': 'application/json' });
      return res.end(JSON.stringify({ error: { message: 'mock upstream error' } }));
    }
    if (key !== 'sk-test-valid' && key !== 'sk-test-invalid-json' && key !== 'sk-test-badjson' && key !== 'sk-test-slow') {
      res.writeHead(401, { 'Content-Type': 'application/json' });
      return res.end(JSON.stringify({ error: { message: 'Incorrect API key provided' } }));
    }
    if (key === 'sk-test-slow') {
      setTimeout(send, 3000);
    } else {
      send();
    }

    function send() {
      let content;
      if (isTest) {
        content = '{"ok": true}';
      } else if (key === 'sk-test-invalid-json') {
        content = '{"scenes": []}';
      } else if (key === 'sk-test-badjson') {
        content = 'This is not JSON at all.';
      } else {
        content = JSON.stringify({ scenes: buildScenes(prompt) });
      }
      res.writeHead(200, { 'Content-Type': 'application/json' });
      res.end(
        JSON.stringify({
          id: 'chatcmpl-mock',
          object: 'chat.completion',
          created: Math.floor(Date.now() / 1000),
          model: payload.model,
          choices: [{ index: 0, finish_reason: 'stop', message: { role: 'assistant', content } }],
          usage,
        }),
      );
    }
  });
});

server.listen(port, '127.0.0.1', () => {
  console.log(`[mock-ai] OpenAI-compatible mock listening on http://127.0.0.1:${port}/v1`);
});
