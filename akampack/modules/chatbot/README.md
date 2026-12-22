# Chatbot module

This module provides an embeddable public chat widget and its isolated administration interface for a Kaveh CMS installation.

## Responsibilities

- Serve the public chat endpoint through the module's declared public entry point.
- Use the CMS shared OpenAI gateway and centrally managed API configuration; the module must not store a separate provider API key.
- Store conversation history, access-code metadata and knowledge files in the private storage directory outside the web document root.\n- Preserve the original company-assistant prompt in `prompts/company-assistant.txt`; the runtime loads this template instead of embedding prompt wording in PHP.\n- Seed the legacy `files/public` knowledge content from `defaults/knowledge/public/` into private storage once on first initialization. Existing public knowledge is never overwritten. Restricted/person-specific sample files and hard-coded legacy identities are not shipped.
- Hash access codes before persistence and apply per-user knowledge access rules.
- Enforce request validation, same-origin protections and database-backed rate limits.

## Administration

Activate the module through the CMS module manager. Administrators with the module's required permission can configure the widget, manage knowledge files and access codes, review conversations, and export conversation records.

## Security boundaries

- Public requests must pass the module-state, origin, content-type, input-size and rate-limit checks.
- Restricted knowledge files are available only when the authenticated access code explicitly permits them.
- Private files must remain outside the document root and use the module's verified private-storage helpers.
- Do not add direct WordPress integration, hard-coded identities, or module-local OpenAI credentials.

The module manifest is the authoritative source for its entry points, permissions, tables and lifecycle contract.
