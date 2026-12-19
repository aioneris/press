# Press AI

Build a [Press by C](https://github.com/aioneris/press) website from a description, with **your own AI**.

Press brings no AI of its own and runs no AI service in between. You connect a provider account you already have (Anthropic or OpenAI), or a model you run yourself behind an OpenAI-compatible API (Ollama, vLLM, LM Studio, LocalAI or a gateway in your own network). Requests go from your server straight to that provider, with your key. Press by C never sees your descriptions, keys or content.

## Privacy first

- **Your key, your account.** Keys are typed into the admin and stored encrypted in your site's database (or set in `.env`). They are write-only: the admin can replace or remove one but never shows it again. Provider costs go to your own account.
- **Your infrastructure, if you want it.** Choose **Private or self-hosted** and nothing leaves your network: the description, the instructions and every answer stay between your site and your model.
- **Nothing kept that you did not ask for.** OpenAI requests are sent with `store: false`. Each build records only what you see on the page: its description, progress, the pages it made, and the tokens it used, so you can check exactly what was asked of your provider.
- **Pictures on your terms.** Drawn artwork is made on your server and sends nothing anywhere. Stock photos (Pexels) and generated pictures (OpenAI) are used only when you choose them, with your keys.
- **Everything is yours afterwards.** A build makes ordinary pages, media and a design. Edit, keep or delete them like anything else; drafts stay drafts until you publish.

## What it adds

- **Website › Build with AI** in the admin, for people who may create pages, edit the design and change settings:
    - **Your AI connection**: the provider, its key, the model, and for a private model its server address. **Test connection** sends one small request.
    - **Build your website**: describe the site, pick where pictures come from, and choose drafts or publish. The page follows the build's progress and links to the pages it made.
- **Commands**: `press-ai:check` (one small request to check the provider) and `press-ai:build` (the same build from the command line).

## How a site is built

In a queued job (`GenerateSite`):

1. **Plan**: one request picks the theme preset, three brand colours, the fonts and layout, the header, pages with outlines, and pictures (`SitePlanner`). `BrandTheme` turns the look into the site's theme: colours are adjusted until they pass the core's WCAG checks (`Contrast::warnings()`) in light and dark mode, and a mode that still fails keeps the preset's colours. Fonts and layout come only from `ThemeOptions`; no CSS is written.
2. **Pages**: one request per page writes its blocks (`PageWriter`). Each block is checked with the core's `BlockRegistry`; errors go back to the model for up to two more tries, and blocks still invalid are left out.
3. **Pictures**: drawn artwork, a stock photo (Pexels) or a generated picture (OpenAI's image API), as the build asks (`Pictures`). Pictures that cannot be had are drawn. Stock photos are credited to the photographer in the media caption.
4. **Install**: the result becomes a starter-template definition installed by the core's `TemplateInstaller`, in one transaction. A published build replaces the starter homepage if nobody has edited it. Drafts leave the live site alone.

Each run is recorded in `press_ai_generations` with its progress, result and token use.

## Providers

One interface (`Aioneris\PressAi\LanguageModels\LanguageModel`) with three drivers:

| Provider     | Driver                     | Notes                                                                                                                                                 |
| ------------ | -------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------- |
| `anthropic`  | `AnthropicLanguageModel`   | The official `anthropic-ai/sdk`. Default model `claude-opus-5-5`, structured JSON output, cached instructions, server-side refusal fallbacks.          |
| `openai`     | `OpenAiLanguageModel`      | `openai-php/client` and the Responses API. Strict structured output; responses are not stored by OpenAI.                                             |
| `compatible` | `CompatibleLanguageModel`  | Any OpenAI-compatible Chat Completions server, called only at the address you give. Asks for structured output and also accepts plain or fenced JSON. |

Self-hosted models need to be capable enough to follow a JSON schema reliably; larger instruction-tuned models work best.

## Configuration

Set the connection in the admin (**Website › Build with AI**), or in `.env`. What is saved in the admin takes precedence.

```dotenv
PRESS_AI_PROVIDER=anthropic          # anthropic, openai or compatible

ANTHROPIC_API_KEY=
PRESS_AI_ANTHROPIC_MODEL=claude-opus-5-5
PRESS_AI_ANTHROPIC_EFFORT=medium     # low, medium, high, xhigh, max
PRESS_AI_ANTHROPIC_FALLBACKS=true

OPENAI_API_KEY=
PRESS_AI_OPENAI_MODEL=               # required when the provider is openai
PRESS_AI_OPENAI_REASONING_EFFORT=    # optional, for reasoning models

PRESS_AI_COMPATIBLE_URL=             # e.g. http://localhost:11434/v1
PRESS_AI_COMPATIBLE_MODEL=           # e.g. llama3.3:70b
PRESS_AI_COMPATIBLE_KEY=             # only if your server needs one

PRESS_AI_PICTURES=drawn              # default picture source: drawn, stock or generated
PEXELS_API_KEY=                      # stock photos; without it, stock pictures are drawn
PRESS_AI_PICTURE_MODEL=gpt-image-1   # generated pictures, with the OpenAI key
PRESS_AI_PICTURE_QUALITY=medium      # low, medium or high

PRESS_AI_TIMEOUT=600                 # seconds per request
PRESS_AI_JOB_TIMEOUT=1800            # seconds one site may take
```

## Queue worker

Sites are built on their own queue connection, `press-ai`, created from the default connection with a retry window longer than the job (the default 90 seconds would start a second build while the first is still running). Run a worker for it next to the usual one:

```bash
php artisan queue:work press-ai --queue=press-ai --timeout=1800 --tries=1
```

With the `sync` queue driver the build runs during the request instead.

## Commands

```bash
php artisan press-ai:check                                  # provider, model, whether a key is set, and a test request
php artisan press-ai:build "A family bakery in Leeds…"      # queue a build (drafts)
php artisan press-ai:build "…" --publish --now              # build in this process and publish
php artisan press-ai:build "…" --owner=owner@example.com    # build as that account
php artisan press-ai:build "…" --pictures=stock             # drawn, stock or generated pictures
```

## Development

The package lives in `packages/press-ai` and is installed from there (a Composer path repository, symlinked into `vendor/aioneris/press-ai`). Tests run with the application's suite, against the real application, and never call a provider:

```bash
php artisan test --testsuite=PressAi
vendor/bin/pint packages/press-ai
```

## Core extension points used

- `App\Extensions\AdminPanelExtensions`: adds **Build with AI** to the admin.
- `App\Extensions\Entitlements`: a build needs `ai_builder` (always included in the open-source edition).
- `App\Templates\StarterHomepage`: replaced by a published build while untouched.
- `App\Blocks\BlockRegistry`: `describe()` for the block reference, `validate()` to check every block.
- `App\Templates\StarterTemplate` and `App\Templates\TemplateInstaller`: install the generated site.
- `App\Services\Design\ThemePresets`, `DesignDocument::HEADER_LAYOUTS` and `App\Templates\SampleImages::SHAPES`: the choices offered to the model.

## License

Press AI shares the [GNU Affero General Public License v3.0 only](LICENSE.md) with Press by C.
