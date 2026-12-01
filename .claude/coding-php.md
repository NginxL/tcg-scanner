# PHP Coding Guidelines

PHPStan, ECS and Rector (`make quality`) enforce part of this: strict types, type coverage, the complexity limits and
the bans on `DateTime`, `empty()` and `dump()`. The rest are guidelines for new code; some older classes do not meet
them yet (a few controllers are not `final readonly`, `RegistrationController` has more than five dependencies).

## Basics

- `declare(strict_types=1)` — first line of every PHP file, no exceptions
- `final readonly class` as default for new classes — only break if extension is needed
- `DateTimeImmutable` always, `DateTime` is forbidden
- Constructor Injection only — no Service Locator, no Property Injection

## Methods

- Max 20 lines per method
- Max 3 parameters — more → DTO or Value Object
- Cognitive Complexity max 8 (enforced)
- One abstraction level per method
- Method names are verbs: `findActiveCards()`, not `cards()`

## Classes

- Max ~150 lines (excluding imports/docblocks)
- Cognitive Complexity max 50 per class (enforced)
- Aim for at most 5 constructor dependencies
- `find*` may return null, `get*` throws exception

## Patterns

- Value Objects for domain concepts (no Primitive Obsession)
- Early Returns — max nesting depth 2
- Composition over Inheritance
- Immutability by Default
- Enums instead of magic values
- Specific exceptions. Catch only to translate or to handle, and log what you catch

## Folder Structure

Domain-based, not framework-based:

```
src/
├── Feature/           ← per domain concept
│   ├── Controller/
│   ├── Entity/
│   ├── Document/
│   ├── Repository/
│   ├── Service/
│   ├── Event/
│   ├── Exception/
│   ├── Query/
│   ├── Store/
│   └── ValueObject/
└── Shared/            ← cross-domain
```

Not: `src/Entity/` or `src/Service/` as flat folders. The HTTP controllers are the exception: they live together in
`src/Controller/`.

## Naming Conventions

- Controller: `{Feature}Controller`
- Service: `{Action}Service` or `{Feature}Handler`
- Exception: `{What}Exception`
- Value Object: name describes the value, e.g. `FindId`, `RequestedObject`
- Test: `{ClassUnderTest}Test`
- Enums: PascalCase Singular
