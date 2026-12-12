# Channel Posts to Google Sheets Importer

This service turns forwarded supplier posts into a wholesale price book.

The live process is the Railway service in `app.py`. Telegram delivers a forwarded post to the webhook, and the service writes the Google Sheet. Nothing has to stay running on a desktop. A local run is optional and is only for testing.

Cloudflare Workers is not part of this system. Railway builds the container from the `Dockerfile`.

## Storefront and business documentation

The project also includes the WordPress/WooCommerce shop and an older PHP storefront.
The ingestion setup below is not a complete specification of the shopping experience.

- [Business flow and pricing rules](docs/business-flow.md): current code behavior,
  proposed first-release ordering flow, and unresolved business decisions.
- [Start here in another chat](docs/project-handoff.md): project context and the current checkpoint.
- [Whole operating-stream roleplay](docs/workflow-roleplay.md): supplier data entry,
  processing, review, pricing, publication, customer UI, order receipt, management,
  fulfillment, and follow-up. [Customer-journey appendix](docs/roleplay-plan.md).
- [Decision log](docs/decisions.md) and [roleplay state](docs/roleplay-state.json):
  explicit requirements, open proposals, and where to resume.
- [GAS-to-bot migration audit](docs/gas-migration-audit.md) and
  [GAS function inventory](docs/gas-migration-inventory.md): reproduced transition
  gaps in the repository versions. Migration is not signed off.
- [Recovered GAS audit](docs/recovered-gas-audit.md) and
  [176-function inventory](docs/recovered-gas-inventory.md): the user-supplied
  `ReferencePrices`, AI, inventory and storefront implementation, its migration
  differences and reproduced defects. [Original source snapshot](legacy-gas/).
- [Storefront design decisions](docs/design-decisions.md): mockup revisions, desktop/phone
  layouts, maximum versus current discounts, and validation boundaries.
- [Interactive mockup v2](design/mockup-v2/): versioned, unapproved design draft.
  Its status and limitations are recorded in the design notes. It does not submit
  orders or replace the live shop.

### GAS source of truth for future chats

The user-supplied export is versioned in
[legacy-gas/recovered-2026-10-25](legacy-gas/recovered-2026-10-25/), with original-file
hashes in its manifest. Start with [the source guide](legacy-gas/README.md), then use
the function inventory to inspect only the needed code. This is the source of truth
for that supplied snapshot; the active deployed version is still unverified. The root
`google_apps_script.js` is an older implementation. No repeat upload is needed when
the chat has access to this repository.

## Features

- **Forwarding import**: Telegram and Bale forwarded supplier posts
- **Google Sheets integration**: Direct import to Google Spreadsheets
- **Configurable**: Easy setup via environment variables
- **Logging**: Comprehensive logging for debugging and monitoring
- **Error handling**: Robust error handling with retry mechanisms

## Quick Start

### 1. Install Dependencies

```bash
pip install -r requirements.txt
```


### 2. Configure Your Credentials

1. Copy the example configuration:
   ```bash
   cp env_example.txt .env
   ```

2. Edit `.env` and fill in your credentials (see setup sections below)

### 3. Run it

Deploy `app.py` on Railway. See `deploy_instructions.md`. The service registers its Telegram webhook from `RAILWAY_PUBLIC_DOMAIN` or `RAILWAY_WEBHOOK_URL`.

To try the webhook on a computer instead, run:

```bash
python app.py
```

The older desktop importers were removed; the Railway service is the only importer.

## Detailed Setup

### Telegram Setup (Forwarding Method)

This project uses a **forwarding approach** - you forward posts from any channel to your bot, and the bot imports them to Google Sheets.

1. **Create a Telegram Bot**:
   - Message `@BotFather` on Telegram
   - Send `/newbot` and follow instructions
   - You'll get a bot token (something like `123456789:ABCdef...`)

2. **Configure in .env**:
   ```
   TELEGRAM_BOT_TOKEN=your_bot_token_from_botfather
   ```

3. **Forward Messages**:
   - Find posts you want to import in any Telegram channel
   - Forward them to your bot (search for your bot's username)
   - The bot will automatically process forwarded messages

**Why this approach?**
- ✅ No API registration required
- ✅ Works with any public channel
- ✅ You control exactly which posts to import
- ✅ No admin rights needed

### Bale Setup

1. **Create a Bale Bot**:
   - Contact `@BotFather` on Bale to create a new bot.
   - Get your bot token.

2. **Configure in .env**:
   ```
   BALE_BOT_TOKEN=your_bale_bot_token
   ```

3. **Forward Messages**:
   - Similar to Telegram, forward posts from any Bale channel to your bot.
   - The bot will process these messages and make them available for import.

### Google Sheets Setup

1. **Enable Google Sheets API**:
   - Go to [Google Cloud Console](https://console.cloud.google.com/)
   - Create a new project or select existing one
   - Enable Google Sheets API

2. **Create credentials**:
   - Go to "Credentials" in the left sidebar
   - Click "Create Credentials" > "OAuth 2.0 Client IDs"
   - Choose "Desktop application"
   - Download the JSON file as `credentials.json`

3. **Configure in .env**:
   ```
   GOOGLE_SHEETS_CREDENTIALS_PATH=credentials.json
   ```

## Usage

### Telegram Forwarding Workflow

1. **Find posts** in any Telegram channel you want to import
2. **Forward them** to your bot (`@molavisale_bot`)
3. The Railway webhook service processes the forwarded post and writes the
   extracted products to the Google Sheet; the owner reviews them in the
   WordPress workbench. There is no desktop importer to run.

## Output Format

Extracted products and offers are written to the Google Sheet (Products and
Offers tabs), which is the system of record for the WordPress shop.

## Optional desktop run

The Railway service replaces a machine that has to stay on. For local testing
only, `python app.py` serves the webhook locally.

## Troubleshooting

### Common Issues

1. **Telegram authentication fails**:
   - Ensure phone number format is correct (+country code)
   - Complete 2FA if required
   - Check that channel username is public or you're a member

2. **Google Sheets permission denied**:
   - Verify `credentials.json` is correct
   - Check spreadsheet sharing permissions
   - Ensure Google Sheets API is enabled

## Security Notes

- Never commit `.env` file or `credentials.json` to version control
- Keep API keys and tokens secure
- Use environment-specific credentials for production
- Regularly rotate API tokens

## Contributing

1. Fork the repository
2. Create a feature branch
3. Make your changes
4. Add tests if applicable
5. Submit a pull request

## License

MIT License - feel free to use and modify as needed.
