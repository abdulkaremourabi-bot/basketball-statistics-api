# Basketball Stats API

A Laravel 12 REST API for managing basketball teams, players, live match tracking, player/team statistics, MVP calculation, and Excel match export.

This repository contains the backend API only (no custom frontend). It is designed as a single-admin system: one administrator manages data and match operations, while match/statistics endpoints are publicly readable.

## Project Status

- Backend: Laravel 12 (PHP 8.2+)
- Auth model: Single administrator using Laravel Sanctum personal access tokens
- Public access: Read-only match/statistics/records endpoints
- Admin access: All management and mutation endpoints
- Tests: PHPUnit feature/unit tests (in-memory SQLite)

> This README documents the **actual implementation** in this repository.

## Main Features

- Team CRUD (with optional logo upload)
- Player CRUD (team-linked players)
- Match creation with starting lineup (5 players) and automatic bench lineup
- Match lifecycle management (start, pause/resume, end period, overtime, end match)
- Live action recording (2PT/3PT/FT, rebound, assist, steal, turnover, foul)
- Substitution flow with lineup state tracking
- Undo last action (including atomic undo of substitution pairs)
- Team/player match statistics and match flow (points by period)
- MVP calculation (efficiency-based)
- Match records listing and detailed record view
- Excel export (`.xlsx`) for completed matches
- Public broadcast events for match updates/actions (Reverb/Pusher-compatible broadcasting config)

## Tech Stack / Dependencies

- PHP `^8.2`
- Laravel Framework `^12.0`
- Laravel Sanctum `^4.3` (API token authentication)
- Laravel Reverb `*` (as declared in `composer.json`; broadcast server support, optional)
- PhpSpreadsheet `^5.7` (Excel export)
- PHPUnit `^11.5` (tests)

Frontend build tooling exists in the repo (Vite/Tailwind) because of the Laravel skeleton, but the application logic implemented here is API-focused.

## Architecture Overview

The codebase follows a simple layered structure:

- **Routes** (`routes/api.php`): API endpoint definitions and auth/public grouping
- **Controllers** (`app/Http/Controllers/Api`): HTTP orchestration, request/response handling
- **Form Requests** (`app/Http/Requests`): input validation
- **Services** (`app/Services`): match lifecycle, actions/substitutions/undo, stats, MVP, export logic
- **Models** (`app/Models`): Eloquent models and relationships
- **Resources** (`app/Http/Resources`): JSON serialization for core entities
- **Events** (`app/Events`): broadcast payloads for match/action updates
- **Migrations/Seeders** (`database/`): schema and seed data

### Key design decisions (current scope)

- **Single-admin model** (no roles/teams/organizations/multi-user permissions)
- **Public read-only access** for match/statistics/records data
- **Sanctum token auth** for mutation/management endpoints
- **Validation-first** request handling via Form Requests
- **Domain safeguards** in services (match state checks, substitution atomicity, undo pairing)

## Folder Structure (high-level)

```text
app/
  Enums/                    # Action/match/period/position enums
  Events/                   # Broadcast events (MatchUpdated, PlayerActionRecorded)
  Http/
    Controllers/Api/        # API controllers (Auth, Team, Player, Match, Action, Stats, Records)
    Requests/               # Form Request validation classes
    Resources/              # API JSON resources
  Models/                   # Eloquent models
  Providers/                # App/broadcast providers
  Services/                 # Business logic (match/actions/stats/mvp/export)
bootstrap/
  app.php                   # Laravel app bootstrap + exception handling
config/                     # Laravel config files (including broadcasting/reverb); Sanctum uses package defaults (no `config/sanctum.php` published)
database/
  migrations/               # Schema migrations (domain + Sanctum tokens migration file)
  seeders/                  # Team/Player/Admin seeders
routes/
  api.php                   # API routes (public + admin-protected)
  channels.php              # Broadcast channels
tests/
  Feature/                  # API feature tests
  Unit/                     # Unit tests
```

## Database Structure (actual migrations)

### Main tables

- `teams`
  - `id`, `name`, `logo`, `is_populated`, timestamps
- `players`
  - `id`, `team_id` (FK), `jersey_number`, `first_name`, `last_name`, `position`, `photo`, timestamps
- `matches` (model: `MatchRecord`)
  - `id`, `type`, `team_id` (FK), `opponent_name`, `team_score`, `opponent_score`, `status`, `current_period`, `is_paused`, timestamps
- `match_periods`
  - `id`, `match_id` (FK), `period_number`, `type`, `duration`, `started_at`, `ended_at`, timestamps
- `player_actions`
  - `id`, `match_id` (FK), `player_id` (FK), `action_type`, `period_id` (FK nullable), `action_timestamp`, `points`, `related_player_id` (FK nullable), `is_undo`, timestamps
- `lineups`
  - `id`, `match_id` (FK), `player_id` (FK), `is_starting`, `is_active`, `fouls`, timestamps
  - unique constraint: (`match_id`, `player_id`)
- `personal_access_tokens` (Sanctum)
  - tokenable morph + token fields
- Standard Laravel tables: `users`, `cache`, `jobs`, etc.

### Relationships (Eloquent)

- Team has many Players
- Team has many Matches (`MatchRecord`)
- MatchRecord belongs to Team
- MatchRecord has many MatchPeriods / PlayerActions / Lineups
- Player belongs to Team
- Player has many PlayerActions / Lineups
- PlayerAction belongs to MatchRecord, Player, MatchPeriod, and optional related Player
- Lineup belongs to MatchRecord and Player

## Authentication & Authorization

### Model (current scope)

- **Single administrator account** manages the system.
- Authentication uses **Laravel Sanctum personal access tokens**.
- Public users can access **read-only** endpoints (teams/players/matches/stats/records/export).
- All mutation/management endpoints require `Authorization: Bearer <token>`.
- Sanctum uses package default configuration (this repository does not include a published `config/sanctum.php`).

### Auth endpoints

- `POST /api/auth/login` (public)
- `POST /api/auth/logout` (admin only)
- `GET /api/auth/me` (admin only)

### Login request example

```json
{
  "email": "admin@example.com",
  "password": "your-password"
}
```

### Login success response (example)

```json
{
  "token": "<plain-text-token>",
  "token_type": "Bearer",
  "user": {
    "id": 1,
    "name": "Administrator",
    "email": "admin@example.com"
  }
}
```

Use the returned token in subsequent admin requests:

```http
Authorization: Bearer <plain-text-token>
Accept: application/json
```

## API Endpoints (actual)

Base URL (local): `http://localhost:8000`

### Authentication

| Method | Endpoint | Auth | Description |
|---|---|---:|---|
| POST | `/api/auth/login` | No | Admin login, returns Sanctum token |
| POST | `/api/auth/logout` | Yes | Revoke current token |
| GET | `/api/auth/me` | Yes | Current authenticated admin |

### Teams

| Method | Endpoint | Auth | Description |
|---|---|---:|---|
| GET | `/api/teams` | No | List teams |
| POST | `/api/teams` | Yes | Create team (supports `logo` image upload) |
| GET | `/api/teams/{team}` | No | Show team (includes players) |
| PUT/PATCH | `/api/teams/{team}` | Yes | Update team |
| DELETE | `/api/teams/{team}` | Yes | Delete team (blocked if team has players or matches) |

### Players

| Method | Endpoint | Auth | Description |
|---|---|---:|---|
| GET | `/api/players` | No | List players |
| POST | `/api/players` | Yes | Create player |
| GET | `/api/players/{player}` | No | Show player |
| PUT/PATCH | `/api/players/{player}` | Yes | Update player |
| DELETE | `/api/players/{player}` | Yes | Delete player (blocked if player has match history) |

### Matches

| Method | Endpoint | Auth | Description |
|---|---|---:|---|
| GET | `/api/matches` | No | List matches (filters: `status`, `date`, `team_id`, `per_page`) |
| POST | `/api/matches` | Yes | Create match + starting lineup |
| GET | `/api/matches/{match}` | No | Show match details |
| PATCH | `/api/matches/{match}/start` | Yes | Start match / start first period |
| PATCH | `/api/matches/{match}/pause` | Yes | Toggle pause/resume |
| PATCH | `/api/matches/{match}/opponent-score` | Yes | Set opponent score |
| POST | `/api/matches/{match}/end-period` | Yes | End current period / auto-create OT when tied |
| POST | `/api/matches/{match}/overtime` | Yes | Add overtime period (only when tied, in progress) |
| POST | `/api/matches/{match}/end` | Yes | End match |

### Actions / Substitutions / Undo

| Method | Endpoint | Auth | Description |
|---|---|---:|---|
| POST | `/api/matches/{match}/actions` | Yes | Record player action |
| POST | `/api/matches/{match}/substitute` | Yes | Substitute players (atomic) |
| POST | `/api/matches/{match}/undo` | Yes | Undo last action (substitution pair undone atomically) |

### Statistics / MVP / Flow

| Method | Endpoint | Auth | Description |
|---|---|---:|---|
| GET | `/api/matches/{match}/team-stats` | No | Team stats for a match |
| GET | `/api/matches/{match}/player-stats` | No | All players stats for a match |
| GET | `/api/matches/{match}/players/{player}` | No | Single player stats in a match |
| GET | `/api/matches/{match}/mvp` | No | MVP for a match |
| GET | `/api/matches/{match}/flow` | No | Points by period |

### Records / Export

| Method | Endpoint | Auth | Description |
|---|---|---:|---|
| GET | `/api/records` | No | List completed matches (filters: `date`, `team`, `team_id`, `score_min`, `score_max`, `per_page`) |
| GET | `/api/records/{match}` | No | Completed match record details (match + stats + MVP + flow) |
| GET | `/api/records/{match}/export` | No | Download XLSX report for a completed match |

## Validation Rules (summary of actual Form Requests)

### Teams
- `POST /api/teams` (`StoreTeamRequest`)
  - `name`: required, string, max 100, unique
  - `logo`: nullable image (`jpg,jpeg,png,webp`), max 2048 KB
  - `is_populated`: nullable boolean
- `PUT/PATCH /api/teams/{team}` (`UpdateTeamRequest`)
  - same fields as `sometimes` (name unique ignores current team)

### Players
- `POST /api/players` (`StorePlayerRequest`)
  - `team_id`: required, exists in `teams`
  - `jersey_number`: required int 0..99, unique within same team
  - `first_name`, `last_name`: required string max 100
  - `position`: required in `G,F,C,GF,FC,PG,SG,SF,PF`
  - `photo`: nullable string max 255
- `PUT/PATCH /api/players/{player}` (`UpdatePlayerRequest`)
  - same as `sometimes`; jersey uniqueness ignores current player within target team

### Matches / Actions
- `POST /api/matches` (`StoreMatchRequest`)
  - `type`: required `official|training`
  - `team_id`: required existing team
  - `opponent_name`: required string max 100
  - `lineup`: required array size 5
  - `lineup.*`: distinct integer, existing player
  - **business rule:** all lineup players must belong to selected team
- `PATCH /api/matches/{match}/opponent-score` (`UpdateOpponentScoreRequest`)
  - `score`: required integer min 0
- `POST /api/matches/{match}/actions` (`RecordActionRequest`)
  - `player_id`: required existing player
  - `action_type`: required valid `ActionType` enum value
  - `period_id`: nullable existing match period
  - `related_player_id`: nullable, different from `player_id`, existing player
- `POST /api/matches/{match}/substitute` (`SubstitutePlayersRequest`)
  - `player_out_id`: required, different from `player_in_id`, existing player
  - `player_in_id`: required existing player

### Query filters
- `GET /api/matches` (`MatchIndexRequest`): `status`, `date`, `team_id`, `per_page`
- `GET /api/records` (`RecordIndexRequest`): `date`, `team`, `team_id`, `score_min`, `score_max`, `per_page`

## Example Requests / Responses

### Create match (admin)

```http
POST /api/matches
Authorization: Bearer <token>
Content-Type: application/json
```

```json
{
  "type": "official",
  "team_id": 1,
  "opponent_name": "Rivals",
  "lineup": [1, 2, 3, 4, 5]
}
```

### Record action (admin)

```json
{
  "player_id": 1,
  "action_type": "shot_2pt_made"
}
```

Response (example):

```json
{
  "action": {
    "id": 10,
    "match_id": 1,
    "player_id": 1,
    "action_type": "shot_2pt_made",
    "points": 2,
    "is_undo": false
  },
  "team_score": 2,
  "opponent_score": 0
}
```

### Validation error (example)

```json
{
  "message": "Validation failed.",
  "errors": {
    "name": ["The name field is required."]
  }
}
```

### Unauthenticated error (example)

```json
{
  "message": "Unauthenticated."
}
```

## Setup (Local)

### Requirements

- PHP 8.2+
- Composer
- SQLite (default) or another Laravel-supported DB
- Node.js/npm (only if you want to build frontend assets; not required for API tests)

### 1) Install dependencies

```bash
composer install
```

### 2) Create environment file

```bash
cp .env.example .env
php artisan key:generate
```

On Windows PowerShell:

```powershell
Copy-Item .env.example .env
php artisan key:generate
```

### 3) Configure environment

Minimum important values in `.env`:

- `APP_KEY` (generated)
- `DB_CONNECTION=sqlite` (default)
- `ADMIN_NAME`, `ADMIN_EMAIL`, `ADMIN_PASSWORD` (for admin seeder)

For SQLite (default), ensure the SQLite database file exists (e.g. `database/database.sqlite`).

### 4) Run migrations (manual step)

```bash
php artisan migrate
```

> This repository includes migrations (including Sanctum personal access tokens). Run migrations in your own environment when ready.

### 5) (Optional) Seed data

```bash
php artisan db:seed
```

This seeds:
- Teams (including `Al-Wahda`)
- Players for team 1
- Admin user **only if** `ADMIN_EMAIL` and `ADMIN_PASSWORD` are set in `.env`

### 6) Start the API server

```bash
php artisan serve
```

API will be available at `http://127.0.0.1:8000`.

## Sanctum Admin Setup

1. Set admin env vars in `.env`:
   - `ADMIN_NAME=Administrator`
   - `ADMIN_EMAIL=admin@example.com`
   - `ADMIN_PASSWORD=change-me`
2. Run migrations and seeders in your environment (manual).
3. Login via `POST /api/auth/login` to obtain a token.
4. Send `Authorization: Bearer <token>` on admin endpoints.

## Broadcasting (Reverb) Notes

- Broadcasting is configured in `config/broadcasting.php` and `config/reverb.php`.
- Match updates/actions are broadcast on public channel `match.{id}`.
- Current broadcast payloads contain match/action scoreboard data only (no auth tokens or admin credentials).
- Reverb setup is optional unless you need real-time consumers.

## Running Tests

Run the full test suite:

```bash
php artisan test
```

Notes:
- Tests use in-memory SQLite (`phpunit.xml`), not your local `.env` database.
- Feature tests cover auth protection, teams/players CRUD, match lifecycle, substitutions, undo consistency, stats/MVP, records, and XLSX export responses.

## Security Notes (important)

- Do **not** commit `.env` or real credentials.
- The repository ignores `.env` and SQLite DB files (`database/*.sqlite*`).
- Auth is a **single-admin** model by design (no fine-grained roles yet).
- Public read endpoints intentionally expose match/records/statistics data.
- Broadcasting channels are currently public and should be treated as public data channels.
- This project has been tested and audited incrementally, but no claim is made of “complete security” or production readiness.

## Troubleshooting

- **401 Unauthenticated on admin endpoints**: login first and send `Authorization: Bearer <token>`.
- **422 Validation failed**: check request body/params against the endpoint validation rules.
- **SQLite errors**: ensure `DB_CONNECTION=sqlite` and the database file exists; run migrations in your environment.
- **Logo upload issues**: ensure `php artisan storage:link` has been run and file permissions are correct.

## Known Limitations / Future Improvements

- No multi-user roles/permissions (only single admin)
- No dedicated API schema/OpenAPI document yet
- Some domain rules can be expanded (more detailed state machine constraints, overtime policy options)
- Additional tests for more edge cases and export content inspection can be added
- Broadcasting auth/private channels can be introduced if match data must not be public

## License

This project is licensed under the MIT License. See the [LICENSE](LICENSE) file for details.