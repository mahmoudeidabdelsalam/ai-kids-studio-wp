# Adapter regression tests

`bash run.sh` exercises, without WordPress, a GPU or a real model:

- `AKS_Core_AI_Provider` (valid reply, 401, 500, malformed JSON) against `mock-ai.mjs`.
- `AKS_Core_Svg_Converter`: the SVG sanitizer (scripts, `foreignObject`, XXE, external references, oversize, truncation),
  the 2048×2048 preprocessing, job lifecycle, and every failure path against `mock-svg.mjs`.

WordPress functions are **stubbed** in the harnesses, so this checks the plugin logic and the HTTP contract,
not a live WordPress install. `mock-svg.mjs` replays fixtures — it is not a converter. A real end-to-end check needs
the actual Unlimited-SVG endpoint and Studio Settings → **Convert a test image**.
