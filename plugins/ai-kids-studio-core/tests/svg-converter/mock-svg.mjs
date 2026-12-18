#!/usr/bin/env node
/**
 * Dev-only stand-in for a vLLM-served Unlimited-SVG endpoint. NOT for production:
 * it does not convert anything, it replays fixtures so the WordPress adapter
 * (request shape, preprocessing, sanitizer, job flow) can be tested without a GPU.
 *
 * Usage: node scripts/mock-svg.mjs [port]   (default 4546)
 * It validates the request like the real model would need it:
 *   - image_url data URL, PNG, exactly 2048x2048 (reference preprocessing)
 *   - text part "<image> SVG:"
 * Behaviour is chosen by the bearer token:
 *   sk-svg-valid     → fixtures/character-raw.svg (no xmlns, no viewBox: sanitizer must repair)
 *   sk-svg-hostile   → SVG with script, onload, foreignObject, external href/url() (must be stripped)
 *   sk-svg-doctype   → SVG with a DOCTYPE/ENTITY (must be rejected)
 *   sk-svg-truncated → SVG cut off mid-way (must fail cleanly)
 *   sk-svg-nosvg     → plain text reply
 *   sk-svg-500       → HTTP 500
 *   anything else    → HTTP 401
 */
import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const port = parseInt(process.argv[2] ?? '4546', 10);
const raw = fs.readFileSync(path.join(here, 'fixtures', 'character-raw.svg'), 'utf8');

const hostile = `<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 100 100" onload="alert(1)">
<script>alert('xss')</script>
<foreignObject width="100" height="100"><div xmlns="http://www.w3.org/1999/xhtml">pwn</div></foreignObject>
<style>@import url(http://evil.example/x.css); .a{fill:red;background:url(http://evil.example/p.png)} .b{fill:url(#g)}</style>
<defs><linearGradient id="g"><stop offset="0" stop-color="#0f0"/></linearGradient></defs>
<a xlink:href="javascript:alert(2)"><rect id="keep" width="10" height="10" fill="url(http://evil.example/f)" onclick="alert(3)"/></a>
<use xlink:href="http://evil.example/sprite.svg#x"/>
<use xlink:href="#keep" id="ok-use"/>
<image href="http://evil.example/track.png" width="5" height="5"/>
<animate attributeName="href" to="javascript:alert(4)"/>
<circle id="c1" cx="50" cy="50" r="20" fill="#ff0000" style="stroke:url(javascript:1);stroke-width:2"/>
</svg>`;
const doctype = `<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><text>&xxe;</text></svg>`;

const server = http.createServer((req, res) => {
  const json = (code, obj) => { res.writeHead(code, { 'Content-Type': 'application/json' }); res.end(JSON.stringify(obj)); };
  if (req.url === '/health') return json(200, { ok: true, service: 'mock-svg' });
  if (req.method !== 'POST' || req.url !== '/v1/chat/completions') return json(404, { error: { message: 'not found' } });
  const key = (req.headers.authorization || '').replace(/^Bearer\s+/i, '');
  let body = '';
  req.on('data', (c) => (body += c));
  req.on('end', () => {
    const behaviors = ['sk-svg-valid', 'sk-svg-hostile', 'sk-svg-doctype', 'sk-svg-truncated', 'sk-svg-nosvg', 'sk-svg-500'];
    if (!behaviors.includes(key)) return json(401, { error: { message: 'invalid api key' } });
    if (key === 'sk-svg-500') return json(500, { error: { message: 'boom' } });
    let p;
    try { p = JSON.parse(body); } catch { return json(400, { error: { message: 'bad json' } }); }
    const parts = p.messages?.[0]?.content;
    const img = Array.isArray(parts) && parts.find((x) => x.type === 'image_url')?.image_url?.url;
    const txt = Array.isArray(parts) && parts.find((x) => x.type === 'text')?.text;
    if (p.model !== 'Unlimited-SVG') return json(404, { error: { message: `model ${p.model} not found` } });
    if (!img || !/^data:image\/png;base64,/.test(img)) return json(400, { error: { message: 'image must be a PNG data URL' } });
    if (txt !== '<image> SVG:') return json(400, { error: { message: 'prompt must be "<image> SVG:"' } });
    const png = Buffer.from(img.split(',')[1], 'base64');
    const w = png.readUInt32BE(16), h = png.readUInt32BE(20);
    if (w !== 2048 || h !== 2048) return json(400, { error: { message: `image must be 2048x2048, got ${w}x${h}` } });
    if (p.max_tokens !== 30000) return json(400, { error: { message: 'max_tokens must be 30000' } });
    const reply = { valid: 'Here is the SVG:\n```svg\n' + raw + '\n```', hostile, doctype,
      truncated: raw.slice(0, raw.length - 200), nosvg: 'I cannot draw that.' }[key.replace('sk-svg-', '')];
    json(200, { choices: [{ message: { role: 'assistant', content: reply } }], usage: { prompt_tokens: 100, completion_tokens: 900, total_tokens: 1000 } });
  });
});
server.listen(port, '127.0.0.1', () => console.log(`mock-svg listening on ${port}`));
