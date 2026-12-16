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
    "render_worker_configured": false
  }
}
```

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
- `accent_color` (string — CSS hex)
- `tags` (array of strings)

Read-only response extras:
- `model_url` — resolved attachment URL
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
| Render Worker URL | Base URL of the Blender/FFmpeg worker |
| Render Worker token | Shared secret for worker callbacks |
| CORS Origins | One origin per line |

---

## Render Worker Integration

The plugin expects the worker to:

1. Accept `POST /jobs` with `X-Worker-Token` header and JSON body `{job_id, site_url, callback, episode, scenes}`.
2. Call back `PUT {callback}` with `{status, progress, output_url?, error?}` and `X-Worker-Token` header.

The worker is **not included** in this plugin. Stories can be created, edited and previewed without it.
