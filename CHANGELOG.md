# Changelog

All notable changes to this project are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

First public release.

### Added

- Card matching by image: a photo is embedded with Voyage `voyage-multimodal-3.5` and matched against the card
  database with MongoDB Atlas Vector Search.
- Camera scan page with automatic capture, a candidate list for uncertain matches, and automatic add to the
  collection for confident matches.
- Card browser (games, sets, cards) and a personal collection.
- Import pipeline for Weiss Schwarz card data (JSON) and a command that generates the embeddings.
- Accounts with email verification. Self-registration is off by default; `app:user:create` and `app:user:verify`
  manage users from the command line.
- Demo mode (`make demo`): try the app without an API key or card data. It uses its own databases, twelve invented
  sample cards and a simulated recognition, and makes no outbound calls.
- Docker setup with FrankenPHP, PostgreSQL and MongoDB: development stack, production image and CI.
