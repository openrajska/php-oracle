# Coding standards

The Extension is Rust. When a rule below and a habit disagree, the language's
own conventions win: the Rust style guide (what `rustfmt` produces), its naming
conventions and Clippy. Community practice fills only what those leave open.

This file grows as the Rust code is reviewed. For now it holds what CI already
enforces.

## Formatting

The code is what `rustfmt` produces with its defaults. Never format by hand
against it; `cargo fmt --check` fails the build.

## Names

| What | Case | Example |
|---|---|---|
| Type, trait, enum variant | `UpperCamelCase` | `Session`, `Kind::ConnectionLost` |
| Function, method, variable, module | `snake_case` | `acquire_session` |
| Constant, static | `SCREAMING_SNAKE_CASE` | `PING_INTERVAL` |

Acronyms are words: `Lob`, `Json`, never `LOB`.

## Lints

Clippy reports no warning. `cargo clippy --all-targets -- -D warnings` fails
the build on any. Silence a lint only on the item where it fires, with the
reason next to it, never for a whole module:

```rust
#[allow(clippy::cast_possible_truncation)] // below 12
```

## Unsafe

Every `unsafe` block has a `// SAFETY:` comment right above it saying why each
condition the call needs holds here. A `pub unsafe fn` documents what its
caller must guarantee in a `# Safety` section.
