=== Sigma ===
Contributors: 21press
Tags: chat, ai, support, knowledge base, help desk
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.3.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A chat box for your site: AI answers drawn only from your own docs and knowledge base, and a message to your team when a visitor wants a person.

== Description ==

Sigma adds a chat box to your site. Visitors ask a question and get an answer from an AI that reads only your own content: the post types you choose (docs, pages, anything public) and a knowledge base of notes you write in Markdown. Answers link to the pages they come from. When the answer isn't in your content, or the visitor asks for a person, they can send a message to your team, which arrives by email.

* Answers come only from your content, with links. A visitor can't talk the AI into other topics or out of its rules.
* A knowledge base: prices, policies and how-tos that your public pages don't cover. It has no page on your site, but every Active entry is sent to your AI provider with every question and the bot can share it with visitors, so keep anything private out of it.
* Your choice of AI provider, with your own API key, stored encrypted: Anthropic (Claude), OpenAI, Google (Gemini), OpenRouter, Mistral, xAI, Perplexity, Azure OpenAI, Ollama or LM Studio on your own server, or any OpenAI-compatible service. Set them up under Settings → API Providers.
* Editable instructions for the bot's tone and scope, with a live preview.
* Handoff to your team by email, through your own SMTP server or WordPress's mail.
* Built-in limits against abuse and runaway costs, optional Cloudflare Turnstile on the contact form.
* Conversations in wp-admin, deleted automatically after the period you set. Works with WordPress's privacy export and erase tools.
* Updates come from GitHub releases, checked against a published sha256 checksum before they install.
* Agent-ready: every feature is a WordPress ability (WordPress 6.9+), so AI agents can run Sigma through Delta's MCP gateway, the WordPress MCP Adapter or the REST API.

Sigma is free. You pay your AI provider for the questions answered (usually a fraction of a cent each; Settings shows this month's usage and an estimate).

== Installation ==

1. Download `sigma-{version}.zip` from the latest release at https://github.com/21press/sigma/releases (not the "Source code" zip).
2. In wp-admin, go to Plugins → Add New → Upload Plugin, choose the zip and activate Sigma.
3. Open Sigma → Settings in wp-admin and follow the setup: add your AI provider and its API key under API Providers, pick it under AI agent → Connection, choose what the bot answers from, set the support email, then show the chat box.

Coming from Delta Assistant? Activating Sigma deactivates Delta Assistant. Your settings, conversations and knowledge base carry over, and you can then delete Delta Assistant safely.

== Frequently Asked Questions ==

= Does Sigma send my content to the AI provider? =

The parts of your chosen content that match the question, all of your Active knowledge entries, and the instructions. See "External services" below.

= Can I use it without an API key? =

The chat box needs an AI provider for answers. Without one, visitors can still send a message to your team.

= Is Sigma translated? =

It's ready for translation (text domain `sigma`, template `languages/sigma.pot`): the settings screens and the chat box follow the site's language once a translation is installed.

= Can an AI agent manage Sigma? =

Yes. Every setting and feature is a WordPress ability in the `sigma/` namespace, which MCP layers such as the Delta theme's gateway or the WordPress MCP Adapter list for agents. An agent acts as the WordPress user it signed in as, with that user's permissions: managing Sigma needs an Administrator. API keys and passwords can be set by an agent but never read back. Abilities that delete data are marked destructive. Turn agent access off under Sigma → MCP Access, or with `define( 'SIGMA_ABILITIES', false );` in wp-config.php. See "Agents and MCP" in the README.

= Can I use a model on my own server (Ollama, LM Studio)? =

Yes: add it under Settings → API Providers; it needs no key. The bot can send up to `context_budget` tokens (90,000 by default) with each question, which many local models can't take. Then the test says "The model's context is too small: pick a model with a larger context, or lower context_budget with sigma/update-settings."

= How do I turn off the update check? =

Add `define( 'SIGMA_DISABLE_UPDATE_CHECK', true );` to wp-config.php, or return false from the `sigma_update_check` filter.

== External services ==

Sigma connects to the services below, only for the features described. It never sends a visitor's name or email address to any of them.

Each AI provider is used only when it is the one picked under AI agent → Connection, and when an admin (or an agent acting as one) presses Test connection or Load models for it under API Providers. Its API key authenticates the requests.

= Anthropic (Claude) =

Used when Anthropic is the AI provider. When a visitor asks a question, the site sends to https://api.anthropic.com: the question and the recent turns of that chat, the instructions, the matching excerpts of your chosen content, all of your Active knowledge entries (with every question), your site's name and address, the page the visitor is on, and today's date. When your content is rebuilt, the site also sends it to Anthropic's free token-counting endpoint to measure its size. Your API key authenticates the requests.
Terms: https://www.anthropic.com/legal/commercial-terms
Privacy: https://www.anthropic.com/legal/privacy

= OpenAI =

Used when OpenAI is the AI provider. When a visitor asks a question, the site sends the same information as above to https://api.openai.com.
Terms: https://openai.com/policies/business-terms
Privacy: https://openai.com/policies/privacy-policy

= Google Gemini API =

Used when Google is the AI provider: the same information as above goes to https://generativelanguage.googleapis.com.
Terms: https://aistudio.google.com/docs/terms
Privacy: https://policies.google.com/privacy

= OpenRouter =

Used when OpenRouter is the AI provider: the same information as above goes to https://openrouter.ai.
Terms: https://openrouter.ai/terms
Privacy: https://openrouter.ai/privacy

= Mistral =

Used when Mistral is the AI provider: the same information as above goes to https://api.mistral.ai.
Terms: https://legal.mistral.ai/terms/commercial-terms-of-service
Privacy: https://legal.mistral.ai/terms/privacy-policy

= xAI =

Used when xAI is the AI provider: the same information as above goes to https://api.x.ai. xAI's legal pages are now published by SpaceX Super Intelligence (x.ai/legal redirects there).
Terms: https://spacexsi.com/legal/terms-of-service-enterprise
Privacy: https://spacexsi.com/legal/privacy-policy

= Perplexity =

Used when Perplexity is the AI provider: the same information as above goes to https://api.perplexity.ai.
Terms: https://www.perplexity.ai/hub/legal/perplexity-api-terms-of-service
Privacy: https://www.perplexity.ai/hub/legal/privacy-notice

= Azure OpenAI and Custom providers =

Used when one of them is the AI provider: the same information as above goes only to the base URL you enter for it. Changing that address clears its saved key, so a key is never sent to a new server.
Azure privacy: https://www.microsoft.com/en-us/privacy/privacystatement

= Ollama and LM Studio =

They run on your own server (http://localhost by default), so nothing leaves it.

= Cloudflare =

* Turnstile, only when you turn on Spam protection: the visitor's browser loads Cloudflare's Turnstile script from challenges.cloudflare.com when the contact form (or a check) needs it, and the site sends the resulting token, your Turnstile secret key and the visitor's IP address to Cloudflare's siteverify service to check it. "Test keys" in Settings sends your secret key with a dummy token.
* IP ranges: when you press "Refresh" next to the Cloudflare IP list in Settings, the site downloads Cloudflare's published IP ranges from www.cloudflare.com. Nothing is sent.
Terms: https://www.cloudflare.com/website-terms/
Privacy: https://www.cloudflare.com/privacypolicy/ and, for Turnstile, https://www.cloudflare.com/turnstile-privacy-policy/

= Gravatar =

When you add team members to the chat box and a member has not chosen a picture, the site asks Gravatar for that member's avatar (WordPress sends a hash of the member's email address) and keeps a local copy, which is what visitors see. Visitors' browsers never contact Gravatar. Turn off team avatars in Settings to skip this.
Terms: https://automattic.com/tos/
Privacy: https://automattic.com/privacy/

= GitHub =

To offer updates, the site asks GitHub at most every 12 hours for the latest release of Sigma (https://api.github.com/repos/21press/sigma) and reads that release's readme.txt; when you update, it downloads the release zip and its checksum. These requests send only "Sigma/{version}" as the user agent, without your site's address. Turn it off with `SIGMA_DISABLE_UPDATE_CHECK`.
Terms: https://docs.github.com/en/site-policy/github-terms/github-terms-of-service
Privacy: https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement

= Speech recognition (the visitor's browser) =

Used when Voice input is on (Settings → AI agent → Voice input; on by default) and the visitor's browser supports it (Chrome, Edge and Safari, not Firefox). When a visitor taps the microphone in the AI chat, the browser itself turns their speech into text with the Web Speech API. Depending on the browser, the audio is processed on the device or sent to the browser maker's speech service (Google for Chrome, Microsoft for Edge, Apple for Safari). Sigma and your site never receive the audio; only the text the visitor chooses to send reaches your AI provider, like typed text. Turn Voice input off to remove the microphone.
Privacy: https://www.google.com/chrome/privacy/, https://www.microsoft.com/en-us/privacy/privacystatement and https://www.apple.com/legal/privacy/

== Privacy ==

Sigma stores chats in your database (two tables) and deletes them after the retention period in Settings (90 days by default). It records the visitor's name and email only when they send a message to your team. Visitor IP addresses are never stored: rate limits use a hash with a salt that changes every day. The WordPress privacy tools (Tools → Export and Erase Personal Data) include Sigma's chats.

== Changelog ==

See CHANGELOG.md in the plugin, or the release notes at https://github.com/21press/sigma/releases.
