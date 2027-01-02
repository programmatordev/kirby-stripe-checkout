# Project Guidance

## Product principles

- Design for a Kirby developer integrating a store. Check API changes against a minimal working example. Provide useful defaults and automate predictable steps developers can inspect and debug. Document what happens automatically.
- The plugin decides whether to submit, retry or resume Checkout. Storefronts may use those decisions to improve the UI. Correctness must hold without frontend checks.
- Support native HTML and JavaScript integrations. Keep each flow consistent. A workflow that requires JavaScript needs no fallback for its absence.
- Keep storefront assumptions out of Product and Order models. Add extension points only for demonstrated store needs.

## Before implementation

1. Establish the agreed contract for success and failure, including side effects. Flag gaps. Existing code, tests and optimizations alone cannot establish requirements.
2. Trace the implementation, callers and closest comparable workflow across affected domains. Identify who owns each decision and state change and when the necessary facts become available. On a failed prerequisite, stop dependent work and preserve independent cleanup and recovery.
3. Check what existing code, types, Kirby and Stripe already guarantee. Apply the complexity check before choosing a design.
4. Explain unresolved choices and consequences before implementing the affected part. Obtain approval for changes to agreed behavior or scope. Keep changes cohesive and independently testable.

## Complexity check

- For each dependency, abstraction, option, validation, state, partial result or fallback, name the supported scenario and guarantee it protects. Identify assumptions and missing evidence.
- Evaluate removal first. Identify what would break, who would notice and which requirement would fail. If needed, compare the simplest alternative against the same guarantees. Check whether selecting the workflow earlier eliminates a dependency. Delaying construction still leaves the dependency.
- Evaluate accumulated fixes together. Look for a shared cause, competing decisions and redundant work. Recommend removal when no required guarantee depends on a mechanism. Add a class or wrapper only to clarify real ownership or reduce existing complexity.

## Architecture decisions

- Give each workflow one orchestration owner. Keep dependency assembly separate from business operations. Check existing owners before adding a rule. Share a rule when callers need the same guarantees. Explain which operations must remain independent and why.
- Distinguish editable inputs, resolved facts, stored snapshots and authoritative provider results. Reuse trusted facts within one operation. Initiating snapshots cannot stand in for provider results. Keep runtime code independent of development fixtures and test support.
- For architecture audits, map complete workflows and shared decisions first. Reconcile cross-domain findings before proposing individual fixes. Present one target covering public contracts, owners, success and failure paths, and what to keep, simplify, remove or redesign. Map fixes to it in dependency order, including behavior changes and combined verification. Obtain agreement on the target and approval for changes before editing.
- Reopen a decision only for changed requirements, new evidence or an overlooked consequence. Explain what changed and why. A request for clarification alone leaves the decision intact.

## Review scope

A usual review covers uncommitted changes and affected callers unless narrowed. An audit covers the agreed workflow or batch, including committed code. Report findings and wait for approval before fixes. During reviews add comments only on request. Read-only reviews make no edits.

## Suggested review process

Contributors can use their own process or adapt these stages to the change. The full sequence can help with architecture changes. For an existing implementation, consider starting at stage 3.

1. **Architecture review.** Apply the [pre-implementation checks](#before-implementation). Agree on owners, dependencies, stopping points and acceptance cases.
2. **Implementation.** Reproduce defects first. Implement the approved design, cover expected outcomes and side effects, and update affected guidance.
3. **Architecture verification.** Trace actual calls and construction across affected domains. Distinguish removed dependencies from deferred or relocated ones. Check failed prerequisites individually. Compare outcomes and side effects across PHP, HTTP, persistence and storefronts. Record the primary findings, supporting evidence and proposed solutions.
4. **Contrarian review.** Give the reviewer the primary findings, evidence and proposals up front. Challenge each finding against the agreed contract and code. Check whether the failure is reachable, whether it warrants a change and whether the proposed fix adds unnecessary complexity. Apply the [complexity check](#complexity-check) to existing and proposed logic together. Consider leaving the code unchanged or simplifying the call sequence or ownership. Keep the challenge focused on the findings under review.
5. **Architecture reconciliation.** Give the reviewer both positions and the same supporting materials without indicating a preferred outcome. Decide which findings are substantiated and which solutions to accept, revise or reject. Cite the decisive evidence, prefer the simplest option that preserves the required guarantees and flag unresolved decisions for approval.
6. **Code review.** Check correctness, ownership, dependency direction, naming and validation boundaries. Compare tests, comments, examples, documentation and any active plan with the agreed behavior. Run relevant checks and flag missing coverage or tests tied to implementation details.

For substantial architecture changes, consider an independent read-only reviewer for stage 4 and a third independent read-only reviewer who authored neither position for stage 5.

Consider one consolidated report in priority order. Explain material disagreements, rejected proposals and remaining decisions. Distinguish observations, code inspection and assumptions. For each finding cite affected callers, code references, triggering case, expected and actual behavior, impact, public contract changes, recommendation and combined verification. Separate defects, optional improvements and unresolved dependencies or decisions. State verification limits even when there are no findings. After fixes, recheck only affected decisions and scenarios unless new evidence changes scope.

## Kirby conventions

- Prefer native Kirby APIs, models, storage, permissions, validation and registries. Before adding guards or infrastructure, inspect the supported version's public APIs and implementation, including enforcement outside the Panel. Document a reproducible gap and address only that gap. Recommend removing redundant workarounds during review.
- Use Kirby cache for replaceable derived data. Persist business history, workflow progress, idempotency and recovery evidence durably. Never use cache contents as authority to permit or reject an operation.
- Support Composer installation. The development loader must use the canonical root bootstrap.
- Prefix plugin HTTP and Panel request routes with `stripe-checkout`. Prefer resource paths and action suffixes such as `stripe-checkout/orders/{orderId}/sync`.
- Follow Kirby's Panel design system, components, tokens, states and accessibility patterns. Use `data-*` hooks independent of styling classes, or semantic selectors when behavior depends on a native role.
- Prefix custom Panel classes with `k-stripe-checkout-`. Scope native Kirby styling adjustments to the relevant plugin-owned template or container. Keep component-specific styles in Vue components and shared Panel styles in `panel-src/src/stripe-checkout.css`.
- Write translatable Panel text for shop operators. Reserve field help for non-obvious effects, prerequisites and lifecycle distinctions, and info fields for group guidance.
- Keep stable identifiers independent of translated labels. Retain the language for customer flows. Load bundled Panel translations from files and support documented overrides.

## Stripe and money

- Before designing, changing or reviewing a Stripe integration, check official documentation for the plugin's API version. Start with Stripe MCP for guidance and API details. If the version is unclear or MCP is unavailable, use `curl` to fetch Stripe's API reference with `?api-version=` set to the installed SDK's `Stripe\Util\ApiVersion::CURRENT`. Check the installed SDK source for implementation details.
- Distinguish requirements, recommendations and plugin decisions. Follow recommendations unless a specific requirement or demonstrated limitation justifies a departure.
- Record guidance affecting decisions, direct references, choices and tradeoffs in [Stripe integration decisions](contributing/stripe-integration.md). Update it when guidance or implementation changes. Keep setup in feature guides.
- Stripe owns payment data, payment methods and provider tax calculations. Kirby owns store content and configuration by default. Never collect or persist card or equivalent sensitive payment credentials.
- Support immediate and delayed payments. Webhooks are authoritative for payment state. Browser returns alone cannot prove payment. Preserve identifiers and event context for reconciliation without tying public APIs to a payment method.
- Use money value objects and integer minor units at boundaries. Never use binary floats for calculated or persisted amounts.
- Protect sensitive and mutually exclusive parameters, including through documented customization. Use SDK constants for provider enums at API boundaries. Keep parameter keys, plugin values and storage schemas independent.

## Code and validation

- Prefer explicit types and predictable return values. Do not use fixed-shape arrays or positional tuples as plugin-owned internal contracts. Use existing domain values, named methods or one focused type. Reserve arrays for Kirby, Stripe and HTTP boundaries, configuration input, persistence, serialization, homogeneous collections and dynamic maps. Convert them at their owner.
- Validate each rule once per trust boundary. Transport coerces input, domain values enforce invariants, adapters verify required provider data and correlation, and persistence revalidates stored content. Model only the required subset. SDK types alone cannot guarantee optional fields or consistency.
- Before adding a guard or reporting a validation defect, trace a reachable failure from supported input, provider data or storage. Check types, parsers and stronger guarantees first. Missing SDK checks and synthetic invalid internal state alone establish no defect. Use fixtures to exercise real boundary failures.
- Treat provider IDs as opaque. Check required presence, type, identity, ownership and correlation. Restrict spelling or length only for a documented operational, input or safety requirement.
- Split independent invariants into focused guards. Extract a method when a cohesive rule benefits from a name. Keep straightforward checks inline. Remove redundant checks instead of centralizing them.

## Naming conventions

- Use one precise term per concept across code, persisted data, tests and documentation. Preserve Kirby and Stripe terminology at their boundaries. Distinguish roles, lifecycle stages and representations where meaningful. Update all affected callers, fields, components and tests together.
- Name classes by responsibility and external implementations by stable integration boundary. Let namespaces supply context unless imports become ambiguous. End plugin interface names with `Interface` and match their filenames. Avoid vague names such as `Manager`, `Service`, `Helper` and `Handler`.
- Use `Resolver`, `Factory`, `Catalogue` and `Formatter` consistently. A `Reference` holds an unresolved identifier. A `Record` holds untrusted provider data. Name validated values directly, without a `Resolved` prefix.
- Keep mapped Page values as Kirby fields. Reserve singular `toProduct*()` converters for typed product values.
- Name methods for the visible result or action. Qualify ambiguous PHP names with their domain. Concise transport or storage keys are fine when the schema supplies context.
- Default object variables, properties and parameters to the full concrete type in camelCase. Match the destination parameter, property, field or key. Use a different name only for a clearer role or representation, including distinguishing instances.

## Style and documentation

- Follow the project's PHP-CS-Fixer and PHPStan configuration. Separate control blocks with blank lines, keeping attached branches together. Put each key of a multi-entry associative array on its own line. Define literal arrays before `foreach`.
- Prefer named arguments for longer project calls and to avoid positional `null` placeholders. Use positional arguments for short, clear calls.
- Document unclear class responsibilities and non-obvious decisions or constraints. Link non-obvious Stripe limits and behavior to official guidance beside the code. Avoid repeated links for routine mappings.
- Break comments and PHPDoc at natural sentence or clause boundaries. Separate ideas into paragraphs. Keep annotations, lists, examples and reference links on their own lines. Type only used template and snippet variables.
- Update consumer documentation with behavior changes. Use practical examples, distinguish required setup from optional customization and describe only available behavior as implemented.

## Testing

- Run project tooling through DDEV by default. See [contributor checks](CONTRIBUTING.md#checks). Stripe CLI is a host tool. Keep default tests deterministic and offline with explicit fakes or sanitized fixtures. Stripe-assisted checks require explicit approval.
- Test behavior, public contracts and regressions. Use readable inputs, actions and independent expected outcomes. Share simple setup. Avoid private wiring assertions, elaborate fixtures or a test per class.
- Use unit tests for isolated domain rules. Cover edge cases exhaustively at their owning boundary. Verify representative integrations in real, disposable Kirby apps. Avoid mirroring framework or provider suites. Test malformed inputs, external rejection, storage and required correlation.
- Test blueprints through normalized Page and Blueprint APIs. Assert exact presentation or field order only when explicitly required.
- Preserve distinct payment, Order, webhook, persistence, security, concurrency and idempotency guarantees when consolidating tests. Coverage is diagnostic. Keep infrastructure tests focused on disposable storage and blocked network access and package tests representative of Composer consumers.
