# Project Guidance

## Product principles

- For changes to the developer-facing API, check the required setup against a minimal Kirby example. Automate deterministic steps when developers can inspect the result and diagnose failures. Document the automatic behavior.
- Keep storefront integrations simple by handling workflow decisions within the plugin whenever possible. A standard integration should work without requiring developers to determine whether Checkout can be submitted, retried or resumed. Expose that information for optional UI enhancements while keeping correctness independent of those enhancements.
- Support both native HTML and JavaScript-driven storefront integrations. Keep each workflow internally consistent. Avoid introducing fallback logic for the absence of JavaScript in workflows that already require it.
- Provide defaults for the standard integration. Add an extension point only for a concrete store requirement. Keep storefront-specific assumptions out of the core product and Order models.

## Before implementation

1. Establish the contract from agreed requirements and supported use cases before evaluating the implementation. State the expected results and side effects for success and failure. Flag gaps instead of inferring requirements from code, tests or optimizations.
2. Before proposing a solution, trace the decision through the affected domains. Inspect the implementation, its callers and the closest comparable workflow. Identify which guarantees each caller relies on, who owns the rule, which data changes and where processing must stop or continue.
3. Identify existing functionality to reuse, simplify or remove. Check what Kirby, Stripe and validated domain values already guarantee at the relevant boundary.
4. Apply the complexity check below to proposed validation, state, abstractions, partial results and fallbacks. When a prerequisite fails, stop work that depends on it. Identify any cleanup or recovery that must still run.
5. Report unresolved behavior choices and their consequences before implementing the affected part. Obtain approval for changes to agreed behavior or scope.

## Complexity check

1. Name the requirement or failure the mechanism addresses.
2. Trace a supported scenario that needs it. Label unverified assumptions and identify what evidence is missing.
3. Evaluate removal first. Identify what would break, who would observe it and which agreed requirement would be violated.
4. Recommend removal when no required guarantee depends on the mechanism. Otherwise compare the simplest viable alternative with the current approach and explain which guarantees each preserves.
5. When several fixes affect the same workflow, trace their combined effect before recommending another patch. Check for a shared cause, duplicated decisions and interactions between fixes. Compare removing or replacing the accumulated logic with extending it.

## Architecture decisions

- Reopen an agreed decision only when a requirement changes, new evidence appears or a previously overlooked consequence affects the decision. State the prior decision, what changed and why it matters. A request to explain a decision alone does not reopen it.
- Compare prerequisites, failure behavior and side effects across the affected workflows. Assign a shared rule to one owner when the guarantees match. Where they differ, explain which operations must remain independent and why. Check whether an existing owner can enforce the rule before adding a local check or a shared abstraction.
- For audits spanning multiple domains, map the end-to-end workflows and shared decisions first. Treat domain findings as provisional until the affected domains have been reviewed together. Resolve conflicting requirements and order changes by dependency in one consolidated proposal.
- Every architecture audit must propose a target architecture before any individual finding is implemented. Describe the public contract, who owns each decision and state change, and where success and failure paths end. Identify what to keep, simplify, remove or redesign. Retaining the current design is valid when the evidence supports it.
- Map each proposed fix to the target architecture. Explain dependencies, behavior changes and how to verify the combined result. Obtain agreement on the target and approval for the changes before editing.

## Review passes

Use the same procedure for usual reviews and architecture audits. A usual review covers the uncommitted changes and affected callers unless a narrower scope is requested. An audit covers the agreed workflow or batch, including committed code.

1. Establish the expected contract as above, then compare actual behavior for the same inputs and failure states.
2. Trace failed prerequisites. Identify dependent work, side effects, partial results or fallbacks that still run and verify why they are required.
3. Compare the same scenario across the PHP API, HTTP responses, persistence and storefront where applicable. Explain intentional differences and flag contradictions.
4. Apply the complexity check to new and inherited logic together. Check prior decisions against the evidence and explain any proposed reversal. Look for repeated validation, duplicated work, unnecessary state and avoidable coupling.
5. Apply the cross-domain checks above before recommending fixes, including in usual reviews. Cite affected callers, flag unresolved dependencies and explain how to verify the combined behavior. Check ownership, dependency direction, naming, domain terminology and opportunities to simplify.
6. Map tests to required behavior. Flag missing coverage and assertions that preserve incidental behavior. Run relevant checks and state what remains unverified.
7. Check comments, documentation, examples and the active plan against the implementation and agreed behavior.
8. Report findings in priority order. Cite the affected code, triggering scenario, expected and actual behavior, impact, recommended action and any change to the public contract. Separate defects from optional simplifications and unresolved decisions. If no findings remain, say so and report verification limits.

Report findings before applying fixes and wait for approval. During a review, add comments only when requested. A read-only review makes no edits.

## Kirby conventions

- Use Kirby's existing core functionality whenever it meets the requirement instead of implementing a plugin-owned equivalent. This applies to features, storage, models, permissions, validation, extension registries, and content APIs, not just alternatives to external dependencies.
- Use Kirby's cache for derived, replaceable data that is safe to lose or reconstruct. Use durable content or operational storage when losing the data would affect business history, workflow progress, idempotency, or recovery. Never use cached data as authoritative evidence for permitting or rejecting an operation.
- Before adding guards, wrappers or infrastructure around a Kirby concern, inspect the supported version's public APIs and implementation, including enforcement outside the Panel. Document the reproducible gap in a supported operation and limit plugin code to that gap. During reviews, recommend removing code when Kirby already provides the required guarantee.
- Composer is the supported installation path. The root plugin bootstrap is canonical; the development-site loader must load it rather than duplicate it.
- Prefix plugin-owned HTTP and Panel request routes with `stripe-checkout`. Prefer resource-oriented paths that identify the target resource in the URL, and use an explicit action suffix for commands, such as `stripe-checkout/orders/{orderId}/sync`.
- Follow Kirby's documented Panel design system. Compose custom interfaces from Kirby components, patterns, states, tokens, and accessibility behavior whenever possible.
- Use dedicated `data-*` attributes for JavaScript behavior hooks and keep styling classes independent. Use semantic HTML selectors when the behavior depends on the element's native role.
- Make Panel configuration understandable to non-developers. When PHP configuration overrides a Panel value, show that the value is locked and explain its source.
- Write Panel labels for shop operators: prefer concrete outcomes over implementation terminology. Use field help for non-obvious effects, prerequisites and lifecycle distinctions, and use an info field only when guidance applies to a whole group rather than one control.
- Support multi-language Kirby sites deliberately. Persist stable identifiers independently from translated labels, and retain the language needed for customer-facing flows.
- Load bundled Panel translations from translation files and allow documented configuration overrides.

## Stripe and commerce boundaries

- Before designing, changing or reviewing a Stripe integration, check the relevant official Stripe documentation for the API version the plugin uses. Distinguish Stripe requirements, Stripe recommendations and plugin decisions. Follow Stripe's recommended approach unless a concrete store requirement or demonstrated limitation justifies a departure.
- Record each Stripe requirement or recommendation that shapes an integration decision in [Stripe integration decisions](contributing/stripe-integration.md). Link directly to the official guidance, explain the plugin's choice and document any departure and its tradeoffs. Update the entry when the guidance or implementation changes. Keep setup instructions in the relevant feature guide.
- Let Stripe own payment data and payment-method behavior. Never collect or persist card or equivalent sensitive payment credentials.
- Delegate capabilities such as payment-method configuration and tax calculation to Stripe when Stripe is authoritative for them; keep Kirby as the default source for store content and business configuration.
- Treat synchronous and asynchronous payments as normal flows. Webhooks are authoritative for payment state; browser returns are a user-experience signal, not proof of payment.
- Preserve useful Stripe identifiers and event context for reconciliation and debugging without coupling the public API to one payment method.
- Use money value objects and integer minor units at system boundaries. Do not use binary floating-point values for persisted or calculated amounts.
- Validate sensitive or mutually exclusive Stripe parameters clearly. Allow advanced customization through documented escape hatches without weakening safe defaults.
- At Stripe API boundaries, use existing Stripe SDK constants for provider-owned enum-like values instead of hard-coded strings. Do not use SDK constants for parameter keys, plugin-owned domain values, or persisted schemas merely because their strings happen to match.

## Architecture and code

- Keep each change small, cohesive and independently testable.
- Prefer explicit domain names and typed objects over ambiguous arrays. Public APIs should be predictable from their names and return types.
- Do not use fixed-shape associative arrays or positional tuples as plugin-owned internal contracts. Return an existing domain value, expose named methods, or introduce one focused typed value when the data represents a real concept. Keep arrays at Kirby, Stripe, HTTP, configuration-input, persistence, and serialization boundaries, and for genuinely homogeneous collections or dynamic maps; convert them at the owning boundary instead of making trusted collaborators remember keys or positions. Simplify the flow instead of adding a wrapper whose only purpose is to hide the same ambiguous structure.
- Validate each rule at the boundary that owns it. Transport adapters may coerce transport values, domain values enforce plugin invariants, provider adapters verify required response completeness and correlation, and persistence revalidates stored content. Do not repeat the same validation after a value has already crossed that boundary within one trusted operation.
- Before adding or retaining validation, check runtime types, parsers, validated values, framework and provider guarantees, and stronger checks in the same operation. Prefer removing redundant checks over wrapping or centralizing them. A missing SDK check alone does not establish a plugin requirement.
- Before reporting a validation defect or adding a guard, identify the plugin-owned contract at risk and trace the failure through a supported input, provider response or persisted record. A synthetic value injected into trusted internal state does not, by itself, establish a reachable failure. Use offline fixtures to exercise real boundary obligations, including malformed external input, corrupted storage, security and required provider correlation; distinguish hypothetical provider behavior from demonstrated defects.
- Treat provider-owned identifiers as opaque values. Do not impose prefixes, character patterns or length limits without a documented requirement needed by the plugin's operation. Validate required presence and types, exact resource identity, ownership and correlation where needed. Persistence must revalidate the local contract, but persistence alone does not justify reproducing provider identifier formats. Keep lexical restrictions only when they enforce an explicit plugin input contract or a concrete safety requirement; type declarations guarantee types, not string contents or complete provider schemas.
- Keep validation conditions focused on one coherent rule. Split independent invariants into separate guard clauses. Extract a private validation method when a cohesive group benefits from a clear name; keep straightforward checks inline. Preserve validation ownership and avoid helpers or abstractions created only to shorten a condition.
- Do not reproduce complete Kirby or Stripe schemas locally. Validate the subset the plugin models or depends on, and let the owning framework or provider reject other semantics. SDK object types alone do not prove that optional fields are present, expanded, or mutually consistent.
- Give each business workflow a clear orchestration owner and keep its main flow easy to follow. Separate dependency assembly from executing business operations.
- Distinguish editable inputs, resolved facts, persisted snapshots, and authoritative provider results, with clear ownership for each. Reuse already-resolved facts within an operation instead of independently reconstructing them in each subsystem; do not substitute initiating snapshots for authoritative results.
- Keep runtime code independent from development-site fixtures and test support.
- Do not add a new abstraction, adapter, dependency, or configuration option without a concrete use case. Introduce a class or wrapper only when it gives a meaningful responsibility a clear home or removes current complexity, not merely to move code elsewhere.
- Add concise class documentation when a class's responsibility is not immediately clear. Add inline comments only for non-obvious constraints, decisions, or edge cases.
- Break comment and PHPDoc prose at sentence or natural clause boundaries, not a fixed column width. Keep related phrases together, avoid unnecessarily long lines, and separate distinct ideas with paragraphs. Preserve annotations, lists, code examples, and reference links on their own lines.
- When code enforces or depends on a non-obvious Stripe-owned limit or behavior, document the reason beside that code with a direct link to the relevant official Stripe reference. Avoid links for routine SDK mappings and avoid repeating the same reference without additional value.
- In templates and snippets, add PHPDoc types for implicit Kirby or passed variables only when those variables are used.
- Use the project's PHP-CS-Fixer and PHPStan configuration as the source of truth for formatting and static analysis.
- Write multi-entry associative arrays with one keyed entry per line. Define literal arrays before `foreach` instead of declaring them inline in the loop header.
- Prefer named arguments for project-owned calls with several parameters and whenever a call would otherwise use positional `null` placeholders. Keep positional arguments for short calls whose meaning remains immediately clear.
- Separate complete control blocks from surrounding statements with blank lines, except at enclosing block boundaries. Keep `else`/`elseif`, `catch`/`finally`, and a do-while's trailing condition attached. PHP-CS-Fixer enforces this with its before-statement rule and the development-only after-control-structure fixer.
- Add translatable labels and messages instead of hard-coded user-facing Panel text.

## Naming conventions

- Let namespaces provide domain context instead of repeating every namespace segment in class names. Use a more explicit name when a class is imported into a broader context and would otherwise be ambiguous.
- Name classes by their responsibility rather than their current implementation technology. Name external implementations after the stable integration boundary, such as an API, rather than the client library used internally.
- Name plugin-owned interfaces with the `Interface` suffix, including their filenames.
- Use precise role names such as `Resolver`, `Factory`, `Catalogue`, `Record`, `Reference`, and `Formatter` consistently.
- Use `Reference` for an unresolved identifier and `Record` for untrusted provider data. Name validated domain values directly, such as `Product`, `Price`, and `StripePrice`; validation is a class guarantee, not a `Resolved` prefix.
- Keep mapped Page values as ordinary Kirby fields. Name plugin-owned Field converters into typed product-domain values with the singular `toProduct*()` prefix, such as `toProductOptions()` and `toProductStripePrice()`; do not apply this prefix to unrelated conversions.
- Qualify ambiguous PHP-facing names such as `source`, `status`, or `reference` with their domain role when multiple meanings coexist. Concise persisted and transport keys may remain generic when their schema context is explicit.
- Name methods for the precise result or action visible at the call site. Qualify ambiguous names when context matters, such as `httpStatus()`, `cached()`, and `normalizeDirectInput()`.
- Use one established term per domain concept across types, methods, variables, persisted data, comments, tests and documentation. Check the existing vocabulary before introducing a name. Use distinct terms only when they convey a meaningful difference in responsibility, lifecycle stage or representation.
- Prefer the most specific accurate term. Avoid broad labels such as `commerce` when the code deals specifically with product pricing, Checkout or Order state. Preserve Kirby and Stripe terminology at their respective boundaries.
- For variables, parameters and properties that hold objects, default to the full concrete type name in camelCase. Keep all meaningful parts of the name even when the surrounding code makes them implicit. Use a different name only when it expresses a clearer role, such as distinguishing two instances of the same type.
- When assigning or passing a value, keep its variable name aligned with the corresponding parameter, property, field or persisted key, such as `conceptName: $conceptName` instead of `conceptName: $alias`. Use different names only to distinguish meaningful roles or representations; avoid shortened names or synonyms for the same concept.
- Avoid vague names such as `Manager`, `Service`, `Helper`, and `Handler` when a more specific responsibility can be named.
- Keep related PHP classes, Panel components, tests, factory methods, and documentation terminology aligned when a concept is renamed.

## Testing

- Run project tooling through DDEV by default. Stripe CLI is an operating-system development tool, not a project dependency.
- Each test must protect an identifiable behavior, public contract or regression. Avoid assertions about private wiring or the existence of a class or method.
- Test blueprint behavior through Kirby's normalized Page and Blueprint APIs. Do not couple tests to raw YAML sections, columns, widths, headings or field order unless that exact presentation is an explicit product requirement.
- Keep scenarios readable: make the relevant inputs, action, and expected outcome visible. Share repetitive setup only when it simplifies the tests; avoid elaborate fixture builders and helpers that hide the scenario.
- Keep expected mapping results independent of the production transformation under test. Use explicit expected values for the contract being verified.
- Put exhaustive edge cases at the boundary responsible for the rule. Use representative integration cases to verify wiring, and retain combinations that exercise meaningful interactions rather than repeating unrelated assertions across a matrix.
- Do not mirror a framework or provider's complete validation suite. Test plugin-owned invariants, boundary translations, safe handling of external rejection, and provider facts the plugin must correlate or persist.
- Organize tests by behavior and responsibility, not a required test-per-class pattern. Consolidate duplicates without removing distinct payment, persistence, security, or concurrency guarantees.
- Keep a small number of infrastructure safety tests for disposable storage and blocked network access; do not build a separate suite for incidental test helpers.
- Use unit tests for isolated domain behavior and integration tests in a real, disposable Kirby application for Kirby contracts.
- Keep the default suite deterministic and offline. Stripe interactions must use explicit fakes or sanitized fixtures unless an explicit Stripe-assisted check is being run.
- Cover correctness-critical payment, order, webhook, and idempotency behavior even when a coverage percentage would not require it. Coverage is a diagnostic metric, not a goal of 100 percent.
- Keep package-install tests representative of the Composer consumer experience.

## Documentation

- Write user documentation alongside the behavior it describes. Use simple terms, practical examples, and clearly distinguish required setup from optional customization.
- Keep repository documentation accurate for the current code; do not describe planned behavior as already available.
