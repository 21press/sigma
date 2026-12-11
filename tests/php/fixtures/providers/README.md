# Provider fixtures (§21, PR 2)

Response bodies each driver must parse, replayed with no network by
`tests/php/unit/includes/ai/class-provider-fixtures-test.php`.

The success bodies and the Google 400 come from Flareo AI 1.1.1's fixtures (the same drivers). The error
bodies (401, 429, context too small) were added for Sigma. All are shaped from each provider's API
reference: Gemini `generateContent` / `streamGenerateContent?alt=sse`, and OpenAI Chat Completions as
served by OpenRouter, Mistral, Ollama and Azure. They were **not** recorded from live calls (no test keys,
and no real keys in this repository). When a real call shows a shape these files miss, update them by hand.
