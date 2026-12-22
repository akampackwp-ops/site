# Chatbot legacy migration record

The former `chatbot-test/` WordPress plugin has been migrated into this module. Runtime code must remain inside `akampack/modules/chatbot/`; the module uses the CMS module contract and shared services rather than WordPress hooks or tables.

## Source-to-module mapping

| Legacy source | Current module destination |
| --- | --- |
| `company-ai-chatbot.php` | `module.php`, `lib.php`, `public.php`, `admin.php` |
| `access-control.php` | Hashed access-code storage and session handling in `lib.php`; management in `admin.php` |
| `admin-chat-viewer.php` | Conversation list, detail, delete and CSV export in `admin.php` |
| `chat.js`, `chat  jadid.js` | `script.js` |
| `chat.css` | `style.css` |
| `comment.svg` | Module-owned `comment.svg` |
| Prompt assembled in `company-ai-chatbot.php` | `prompts/company-assistant.txt`, loaded by `lib.php` |
| `files/public/moarefi panter.txt` | `defaults/knowledge/public/moarefi-panter.txt` |

## Preserved behavior

- Public knowledge is the default access scope.
- Additional knowledge scopes are isolated by access level; restricted files use explicit per-person access-code allowlists.
- Access codes are hashed at rest. Legacy hard-coded sample identities and codes are not carried over.
- Conversation history, cache, access management, CSV export, Telegram forwarding for unanswered questions, and widget settings are managed by the module.
- The chatbot uses the CMS central OpenAI configuration and usage logging. It has no separate OpenAI key.
- The original assistant prompt wording is preserved in a standalone template so future role-specific prompts can be added without embedding long prompt text in PHP.

## Data handling

The public Panter knowledge file is retained as a migration reference, not silently loaded into the live knowledge base: it contains sample data for a different organization. The old `files/media` sample files are not copied because they contain person-specific test information. Administrators should add approved public and restricted knowledge through this module's private knowledge manager.

## Future extension boundary

The current profile remains a general company assistant. Future profiles such as medical assistant or receptionist should be added as explicit role configurations with their own prompt and knowledge scopes; this migration does not claim those roles are implemented.
