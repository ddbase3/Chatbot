# Chatbot

Chatbot provides a configurable BASE3 chat application that is independent of the concrete agent runtime. It consumes the shared AssistantFoundation contracts and owns its REST/SSE transport, chatbot configuration and server-side conversation endpoints.

## Runtime boundary

`Base3\Chatbot\Service\AbstractChatbotService` calls `Base3\AssistantFoundation\Api\IAgentExecutionService::execute()` for every agent-backed turn.

- REST uses a collecting event sink and formats the terminal result as JSON.
- SSE uses the Chatbot-owned `SseAgentEventSink`.
- MissionBay and alternative runtimes are selected per chatbot record without changing the chatbot service or UI protocol.
- Runtime-specific configuration is supplied through the shared `IAgentConfigFormService` contract.
- Conversation operations use the runtime-neutral `IAgentConversationService` contract.
- Isolated title and opening-message tasks use `IAgentTextTaskService` and cannot write conversation memory or execute tools.

Chatbot imports neither MissionBay nor NeuronAi contracts.

## Large prompts and SSE

Browser `EventSource` supports GET only, while chatbot prompts can exceed practical URL limits. Chatbot therefore owns a two-step, single-use turn transport:

1. `chatbotturnprepare` receives the complete turn through POST.
2. `SessionChatbotTurnRequestStore` stores the payload for at most five minutes and returns an opaque random ID.
3. `chatbotturnstream` claims and deletes the turn by ID.
4. The stream endpoint resolves the selected `IChatbotService` and executes it directly.

There is no internal HTTP or cURL request. The session lock is released before the long-running agent execution starts.

The session-backed request store is the default implementation. Multi-node installations can replace `IChatbotTurnRequestStore` through DI with a shared store without changing the browser protocol.

## Canonical chatbot configuration

A chatbot instance stores one named settings dataset in `ISettingsStore`. The dataset contains UI options, runtime configuration, reference configuration and the selected agent profiles.

The canonical chatbot UI fields are:

```text
chatbot_backend
use_markdown
use_icons
use_voice
use_dialog
chat_history_enabled
chat_history_panel_mode
automatic_chat_titles
main_headings
first_message_mode
first_messages
ai_notice_text
ai_notice_position
transport_mode
reference_mode
reference
reference_provider
default_lang
speech_to_text_service
text_to_speech_service
```


`speech_to_text_service` and `text_to_speech_service` use an empty value for the browser implementation and `off` for a disabled function. A disabled speech function does not create its control in the chatbot. `use_dialog` enables alternating voice interaction only when both speech-to-text and text-to-speech are enabled. When disabled, speech-to-text stops only through the microphone control.

`chat_history_panel_mode` accepts:

```text
responsive
open
closed
```

`main_headings` and the first chat message are independent scopes.

- `main_headings` contains presentation headings outside the conversation. With one entry the heading is fixed. With several entries one is selected randomly for each new chat. With no entries no heading is shown. The heading disappears as soon as the conversation contains a message.
- `first_message_mode` accepts `none`, `random`, and `contextual_ai`. This setting controls a real first assistant message stored in the conversation.
- `first_messages` supplies the pool for the random first assistant message and is ignored for the other modes.
- `contextual_ai` creates an isolated model response using the current reference, context profile and a non-executable description of the configured tools. The result is stored as the first real assistant message.

The `base_prompts` and persisted `use_threads` fields are not part of the configuration model. The ModularChatbot uses the ConversationPlugin for server-backed conversations.

`ai_notice_text` is mandatory. `ai_notice_position` accepts `above_composer` and `below_composer`; the default is `above_composer`. The configuration display loads its labels from `lang/Configuration`.

## Conversation identity

A persisted chatbot is identified by its SettingsStore `config_group` and `config_name`. `ChatbotConversationChannelResolver` derives one stable server-side `conversation_channel_id` from that identity. The browser cannot provide or override the channel ID.

A turn may additionally contain a `conversation_id` for one chat inside that channel. The configured conversation-memory backend determines the owner from the authenticated user or active session. No owner or channel value is accepted from the browser.

Different chatbot settings records therefore receive different conversation channels even when they use the same runtime, agent flow and memory profile.

Conversation memory remains optional. A chatbot without a `memory_profile` renders and executes normally, but its conversation endpoint URLs are empty and its history is not retained by a conversation memory.

## Conversation endpoints

The public display provides these URLs when conversation memory is configured:

```text
chatbotconversationstate
chatbotconversationcreate
chatbotconversationactivate
chatbotconversationrename
chatbotconversationdelete
chatbotconversationtitle
```

All endpoints resolve the chatbot configuration from `config_group` and `config_name`. Mutating operations accept POST. The state endpoint accepts GET and POST.

Responses use this shape:

```json
{
  "ok": true,
  "data": {
    "state": {}
  }
}
```

Errors use:

```json
{
  "ok": false,
  "error": {
    "code": "conversation_error",
    "message": "..."
  }
}
```

The state contains the conversation list, the active conversation, its messages, the assistant node ID and warnings.

When no conversation exists, the state service creates one canonical conversation and persists its opening message. Deleting the last conversation creates a new empty conversation using the configured main heading and first-message settings.

## Automatic titles

`chatbotconversationtitle` creates a title only when:

- automatic titles are enabled,
- the active title source is `temporary`,
- one complete user/assistant turn exists.

The task receives only the first complete turn. It does not include context or tool profiles, cannot execute tools and cannot write memory. Manual titles have source `manual` and are never overwritten.

A title-task failure leaves the temporary title unchanged and is written to the configured logger.

## Chatbot backend selection

The configuration UI has one backend field. It combines direct chatbot services and registered agent runtimes in one list, for example:

- Dummy Chatbot Service
- MissionBay
- Neuron AI

Choosing a runtime activates only that runtime's configuration fields. The chatbot stores `chatbot_backend=runtime:<id>` while Agent Admin stores `agent_runtime=<id>`. Both paths execute through the same AssistantRuntime router.

The Dummy Chatbot Service also uses the canonical opening-message configuration. It no longer owns a separate hard-coded greeting pool.

## Runtime form data contract

`IAgentConfigFormService::assignViewData()` receives persisted or normalized settings. Host displays must not pass values that were already transformed by `settingsToViewValues()`, because runtime-specific structured values such as a MissionBay `agent_flow` would otherwise be converted twice and lost.

## Public display

`Base3\Chatbot\Content\ChatbotDisplay` remains the stable public BASE3 display. It resolves the chatbot backend, SettingsStore identity, feature configuration and service URLs, then delegates rendering to `Base3\UiFoundation\Api\IChatbotDisplay`.

ClientStack owns the browser implementation. The ModularChatbot is the active implementation and receives optional response extensions through the generic extension configuration supplied by Chatbot.

## Optional configuration resources

`ChatbotConfigDisplay` accepts an optional `resources` entry in its `setData()` input.
If it is absent or has `enabled: false`, the agent-runtime form omits the file upload
section and continues to render the remaining chatbot configuration. This state does
not create an upload endpoint or enable server-side file access.

When the host explicitly sets `enabled: true`, it must also supply a non-empty
`endpoints` array with its own authorized file-management endpoints. Missing
endpoints remain a configuration error. Resource files and access control remain
owned by the configured host backend, not by Chatbot. This option is display
configuration, not part of the persisted `ISettingsStore` chatbot settings. A
host that loads this display through AJAX must pass the same trusted display
configuration on that request; a URL query parameter alone is not a resource
authorization mechanism.

## Speech services per chatbot instance

`ChatbotConfigDisplay` stores speech selections in the SettingsStore record identified by `config_group` and `config_name`. The public `ChatbotDisplay` uses the same identity and never exposes provider service IDs to the browser.

The browser-facing `realtimespeechtotextsession` and `texttospeech` outputs load the selected service from that chatbot record before delegating to the neutral AssistantFoundation speech contracts. Different chatbot instances can therefore use different STT and TTS services without a global client-side selection. The chatbot uses realtime sessions for speech input and the streaming TTS operation for assistant speech; the service settings themselves do not store a streaming mode.

An empty STT or TTS selection keeps the corresponding browser speech provider active.

## Requirements

- PHP 8.1 or newer
- BASE3 Framework
- AssistantFoundation
- AssistantRuntime
- UiFoundation
- an `IChatbotDisplay` implementation from ClientStack or the host project
- an `IAgentExecutionService` implementation for agent-backed backends

## License

GPL-3.0. See `LICENSE`.

## Documentation

- [Frequently Asked Questions](docs/faq.md)
- [Privacy and data processing](PRIVACY.md)

### System-wide diagnostics only

The former `TransientChatSessionDiagnosticCheck` has been retired because it only examined the current administrator session and therefore could not support installation-wide privacy reporting. The session-backed turn and draft stores remain unchanged. Actual physical session expiration and backend-wide cleanup must be verified through the owning host session backend. MissionBay provides separate system-wide checks for persistent conversation ownership and removed chatbot configuration references.

## Discoverable chatbot settings

`Base3\Chatbot\SettingsTab\ChatbotSettingsTab` supplies the first-level Settings group. `ChatbotconfigSettingsTab` contributes a configuration subtab for the default `chatbot/default` dataset. It uses the established `Base3\UiFoundation\Api\ISettingsTab` and `IClassMap` discovery path; no manual tab list is required.

The subtab implements `IFeature` and defaults to the BASE3 `administration` audience. Both Settings visibility and direct `ChatbotConfigDisplay` access use the existing `IAuthorizationService`. The display continues to support host-provided instance configuration through `setData()`. Host-specific chatbot instances, including ILIAS UIHook instances, must be contributed by their host plugin with the correct instance data; the generic default tab does not replace such host-specific configuration. UI labels belong exclusively to `Chatbot/lang/Settings/`.


## Phase 2: Project-owned configuration display data (2026-11-05)

`ChatbotconfigSettingsTab` now accepts an optional constructor argument
`chatbotConfigDisplayData` (an array). When provided by the project DI
composition, it returns the array through the existing `ISettingsTab`
`getDisplayData()` contract. `SettingsDisplay` applies the data to the existing
`ChatbotConfigDisplay` and its resource section. Nothing is persisted in a
second settings location. Existing installations that do not compose such
data continue using the original default `chatbot/default` behavior.

The BASE3 Chat project supplies the `chatbot/default` identity and the existing
ClientStack FileManager endpoint URLs. Other hosts supply their own trusted
display data without creating separate Settings tabs or configuring endpoints
from request parameters.

Provider speech selections in chatbot administration use the runtime-bound `IServiceConfigurationService` from AssistantFoundation. The active runtime supplies the effective STT/TTS catalog; only effectively enabled configurations are offered. MissionBay binds this contract in its plugin initialization. Hosts supplying another provider settings implementation must bind the same contract. No separate speech configuration catalog is introduced.

## Optional remote workspaces

With MissionBay, select `workspace_service` independently of `memory_profile`.
The existing conversation endpoints remain responsible for chat identity. A
session-only workspace uses the existing transient draft store, not a conversation
memory backend. The workspace panel supports file picker/drag-and-drop upload,
immutable artifact downloads and explicit skill installation. A new session-only
chat releases the preceding workspace. With a normal memory profile, conversation
operations keep using that memory. See MissionBay's README for configuration and
live acceptance.

The existing workspace endpoint accepts `area=input` on list/download
requests to list actual input files (with a separate cursor) or download a
canonical input path at the exact ETag. To remove an uploaded file, the Input
card sends a confirmed same-origin POST to the same endpoint with
`X-BASE3-Workspace: 1`, `workspace_action=delete`, `area=input`, `path` and
the browser-encoded revision in `etag`. The verified conversation and configured runtime enforce
write authorization and delete that exact revision. GET, cross-site, stale,
missing, unallocated and foreign-conversation requests fail. The runtime
does not allocate on deletion. Default list/download behavior remains the
immutable published artifact catalog. Raw work/output paths cannot be
downloaded or deleted by the input operations.

### Artifact links in assistant messages

With Markdown rendering enabled, ask the agent to publish a file from
`output/` or list previously published artifacts, then return the provided
`download_url` as a Markdown link. The existing `ILinkTargetService`
generates the link for the conversation workspace output using the current
chatbot identity, conversation ID, artifact ID and ETag. The workspace panel
continues to use the same authenticated download action. No change to the
provider or workspace selection is needed. A link
does not grant access: it works only while the current actor is allowed,
the conversation and artifact exist, and the published revision is valid.
The same behavior applies to session-only workspaces until their session
scope is released or expires.

### Browser revision transport

Workspace ETags are opaque strong HTTP validators and include their quotation
marks. The authenticated chatbot output expects the browser to send `etag`
and `catalog_etag` as `b64u.` followed by unpadded RFC 4648 base64url of the
complete original ETag (for example `"r1"` becomes `b64u.InIxIg`). The
existing output strictly decodes and validates the parameter before forwarding
it unchanged to the configured runtime. This applies to artifact/input
downloads, input deletion and both direct archive and artifact skill
installation. Lists and upload results retain their original JSON metadata;
`sha256`, paths and IDs remain unchanged. The sandbox API, host request
handling and authorization/revision checks are not modified.

Complete, correctly quoted ETags in existing links or form requests are still
accepted. Quote-stripped bare values, malformed tokens and weak validators
are rejected rather than guessed. When the host has previously removed the
quotes, reload the conversation in the updated ClientStack or access its
Output list to rebuild the download card from the authorized artifact
metadata. An old raw hyperlink copied outside the UI can still fail on such
a host. No artifacts have to be regenerated.

## Long-running REST and SSE turns

The shared turn responder releases the existing session after request preparation/claim and before executing a turn or starting SSE. A failed release prevents execution. Pending turn tickets and draft read/modify/write operations use the existing injected ISession in short scopes. Cancellation uses the original turn session key; no new state store is introduced. External factories for ChatbotTurnResponder and SessionChatbotTurnRequestStore must inject the same ISession from the host container. This releases the PHP session lock, not the webserver request lifetime; HTTP, proxy and PHP limits still apply.
