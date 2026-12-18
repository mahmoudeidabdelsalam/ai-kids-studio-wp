# AI Kids Studio Core — WordPress Plugin

REST API backend for the AI Kids Studio Next.js application.

## REST API Reference

Base URL: `https://your-site.com/wp-json/ai-kids-studio/v1`

Authentication: **WordPress Application Password** sent via HTTP Basic Auth
(`Authorization: Basic base64(user:app-password)`).  
⚠️ Always route authenticated requests through a **server-side proxy** (e.g. Next.js Route Handlers). Never send credentials from browser JavaScript.

---

### Health

| Method | Path | Auth |
|--------|------|------|
| GET | `/health` | Public |

Response:
```json
{
  "ok": true,
  "data": {
    "status": "healthy",
    "plugin": "ai-kids-studio-core",
    "version": "1.0.0",
    "wp": "7.1.5",
    "time": "2026-12-04T00:00:00+00:00",
    "ai_configured": false,
    "render_worker_configured": false,
    "svg_converter_configured": false
  }
}
```

---

### Assets (upload)

| Method | Path | Description |
|--------|------|-------------|
| POST | `/assets` | Multipart upload, field `file`. Allowed: `glb`, `gltf`, `png`, `jpg`, `webp`, `gif`, `svg` (max 50 MB) |

Content is sniffed, not trusted by extension (GLB must start with `glTF`, glTF must parse, images must be real images).
**SVG uploads are never stored raw** — they go through the same sanitizer as converted SVGs. Response: `{ ok, data: { id, url, mime, kind: "model"|"image"|"svg", thumbnail_url } }`.

---

### Image → SVG (Unlimited-SVG)

Converts a character/background image into an editable SVG with [baidu/Unlimited-SVG](https://github.com/baidu/Unlimited-SVG).
The model needs an **NVIDIA GPU** and is served by vLLM as an OpenAI-compatible API, so it runs on a separate host
(not inside WordPress, not on Cloudflare Free). Until an endpoint is configured every route answers
`503 aks_svg_not_configured` — nothing is simulated.

| Method | Path | Description |
|--------|------|-------------|
| POST | `/svg/convert` | Body `{source_attachment_id, target: "character"\|"background", temperature?}`. Creates a job → `202` |
| GET | `/svg/jobs/{id}` | `queued` → `processing` → `completed` (with `result`) or `failed` (with `error`). Jobs expire after 3 days |
| GET | `/svg/test` | Admin only. Converts a generated test image end-to-end |

Pipeline: source image → composited on white → fitted into a gray 2048×2048 PNG (same preprocessing as the reference client) → `POST {base}/chat/completions`
(`<image> SVG:` prompt, `max_tokens` 30000) → first `<svg>…</svg>` → **allow-list sanitizer** → stored as an attachment flagged `aks_svg_sanitized`.

The sanitizer drops scripts, `foreignObject`, animation elements, event handlers, `javascript:`/external `href`s and `url()`s, `@import`,
DOCTYPE/ENTITY (XXE) and anything over 5 MB; it repairs missing `xmlns` and derives a `viewBox` from `width`/`height`.
A conversion is never linked automatically: the client previews it and then sets `svg_attachment_id` (or the background's `attachment_id`).

Jobs run through **WP-Cron** (`aks_svg_run_job`). On production, trigger cron from the system (`wp cron event run --due-now` every minute)
so jobs do not depend on site traffic.

**Serving the model** (on the GPU host, see the Unlimited-SVG README for the exact, current command and weights):
serve it with vLLM, note the `--served-model-name` (default expected here: `Unlimited-SVG`) and the port, then set
the base URL to e.g. `http://gpu-host:10000/v1` in Studio Settings and press **Convert a test image**.

**Backgrounds (the intended use).** Unlimited-SVG is used for **backgrounds**: in the studio UI, uploading a PNG/JPG/WebP background
starts a conversion job automatically; when it completes the background's `attachment_id` is switched to the sanitized SVG and the
background reports `kind: "svg"`. The Next.js scene preview then animates it (slow camera drift, depth-based parallax per top-level
layer, and cloud/sun/water/tree/star/bird motion for layers whose `id`/`class` names say so; full-canvas layers such as the sky stay
still). If conversion is not configured or fails, the original image is kept as a static background. Characters are uploaded as 3D models.

**2D puppets.** The Next.js app animates a sanitized SVG with the Web Animations API. Layers named `head`, `mouth`, `arm-right`,
`leg-left`, `leg-right` move individually; any other SVG moves as one body. A model's redraw is flat artwork, not a rig, so
per-limb motion only works when those ids exist (rename layers in the SVG if needed).

---

### Characters

| Method | Path | Description |
|--------|------|-------------|
| GET | `/characters` | List all characters |
| POST | `/characters` | Create a character |
| GET | `/characters/{id}` | Get one character |
| PUT/PATCH | `/characters/{id}` | Update a character |
| DELETE | `/characters/{id}` | Delete a character |

Fields:
- `name` (string, required on create)
- `description` (string)
- `model_attachment_id` (integer — WP Media Library GLB/glTF attachment ID)
- `svg_attachment_id` (integer — a **studio-sanitized** SVG attachment for a 2D puppet; see [Image → SVG](#image--svg-unlimited-svg). Arbitrary Media Library SVGs are rejected with `aks_invalid_svg`)
- `accent_color` (string — CSS hex)
- `tags` (array of strings)

Read-only response extras:
- `model_url` — resolved attachment URL
- `svg_url` — resolved SVG URL (empty when none)
- `render_mode` — `2d` (SVG puppet) \| `3d` (GLB/glTF) \| `image` (still picture) \| `none`. A sanitized SVG wins over a model
- `thumbnail_url` — post thumbnail or attachment image preview
- `animations` — array of `animation_id` strings compatible with this character

---

### Backgrounds

| Method | Path | Description |
|--------|------|-------------|
| GET | `/backgrounds` | List all backgrounds |
| POST | `/backgrounds` | Create a background |
| GET | `/backgrounds/{id}` | Get one |
| PUT/PATCH | `/backgrounds/{id}` | Update |
| DELETE | `/backgrounds/{id}` | Delete |

Fields:
- `name` (string, required)
- `description` (string)
- `attachment_id` (integer — image or GLB Media Library attachment)
- `tags` (array)
- `camera_default` (object — `{type, position, target, zoom}`)

---

### Animations

| Method | Path | Description |
|--------|------|-------------|
| GET | `/animations` | List all animation records |
| POST | `/animations` | Register an animation clip |
| GET | `/animations/{id}` | Get one |
| PUT/PATCH | `/animations/{id}` | Update |
| DELETE | `/animations/{id}` | Delete |

Fields:
- `name` (string, required)
- `animation_id` (string, required, unique — `/^[a-z0-9_]{2,64}$/` — the clip name used in scene data and by the planner)
- `clip_name` (string — exact clip name inside the GLB file)
- `duration` (float, seconds)
- `category` (string — `idle|walk|run|talk|gesture|emote|action|custom`)
- `loop` (boolean)
- `character_ids` (array of integers — empty means universal / compatible with all)

---

### Episodes

| Method | Path | Description |
|--------|------|-------------|
| GET | `/episodes` | List episodes |
| POST | `/episodes` | Create episode |
| GET | `/episodes/{id}` | Get episode with scene count and characters/backgrounds |
| PUT/PATCH | `/episodes/{id}` | Update episode |
| DELETE | `/episodes/{id}` | Delete episode |
| **POST** | `/episodes/{id}/plan` | **Plan scenes from story text** |
| GET | `/episodes/{id}/scenes` | Get episode scenes with validation |
| POST | `/episodes/{id}/scenes` | Replace episode scene list |

#### Plan endpoint body
```json
{
  "story_text": "Arabic story text…",
  "character_ids": [1, 2],
  "background_ids": [3],
  "save": true
}
```
`save: true` saves the scenes to the database immediately.

Response `source` field: `"ai"` or `"fallback"`.

---

### Scenes

| Method | Path |
|--------|------|
| GET | `/scenes` |
| GET | `/scenes?episode_id={id}` |
| GET | `/scenes/{id}` |
| PUT/PATCH | `/scenes/{id}` |
| DELETE | `/scenes/{id}` |

Scene structure:
```json
{
  "scene_number": 1,
  "title": "Opening",
  "duration": 6.5,
  "background_id": 3,
  "characters": [
    { "character_id": 1, "animation_id": "idle_standing", "position": [-1.5,0,0], "scale": 1 }
  ],
  "dialogue": [
    { "character_id": 1, "text": "مرحبا!" }
  ],
  "camera": { "type": "wide", "position": [0,2.5,8], "target": [0,1,0], "zoom": 1 },
  "transition": "fade",
  "sfx": ["birds"]
}
```

Camera types: `wide | front | close | side | top | custom`  
Transitions: `none | fade | slide | zoom`

---

### Render Jobs

| Method | Path | Description |
|--------|------|-------------|
| GET | `/render-jobs` | List jobs |
| GET | `/render-jobs?episode_id={id}` | Jobs for one episode |
| POST | `/render-jobs` | Create a render job for an episode |
| GET | `/render-jobs/{id}` | Job status |
| PUT | `/render-jobs/{id}` | Update status (worker or admin) |

Statuses: `not_configured | queued | processing | completed | failed`

When no Render Worker URL is configured, jobs are created with status `not_configured`.

---

## Settings

**Episodes → Studio Settings** in the WordPress admin:

| Option | Description |
|--------|-------------|
| AI Provider | `none` or `openai` (OpenAI-compatible) |
| AI base URL | e.g. `https://api.openai.com/v1` |
| AI API key | Server-side only, never exposed |
| AI model | e.g. `gpt-4o-mini` |
| SVG endpoint base URL | OpenAI-compatible Unlimited-SVG endpoint, e.g. `http://gpu-host:10000/v1`. Empty = disabled |
| SVG API key | Optional bearer token |
| SVG model name | Served model name (default `Unlimited-SVG`) |
| SVG temperature | 0–0.3 flat cartoons/diagrams, 0.5–0.8 natural scenes |
| SVG timeout | Seconds to wait for a conversion (default 900) |
| Render Worker URL | Base URL of the Blender/FFmpeg worker |
| Render Worker token | Shared secret for worker callbacks |
| CORS Origins | One origin per line |

---

## Render Worker Integration

The plugin expects the worker to:

1. Accept `POST /jobs` with `X-Worker-Token` header and JSON body `{job_id, site_url, callback, episode, scenes}`.
2. Call back `PUT {callback}` with `{status, progress, output_url?, error?}` and `X-Worker-Token` header.

The worker is **not included** in this plugin. Stories can be created, edited and previewed without it.
