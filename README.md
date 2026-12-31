English | [العربية](README.ar.md)

# Delivery Management API with Laravel Reverb & PostGIS (Experiment)

A Laravel (PHP) service to handle deliveries and agent tracking.

### Get Started

#### Prerequisites

- Docker and Docker Compose
- PHP >= 8.3 and Composer
- Node.js 20+ and npm (for the experiment/agent scripts and frontend assets)

#### Run the API

1. Install PHP dependencies:

```bash
composer install
```

2. Create the environment file and generate the application key:

```bash
cp .env.example .env
php artisan key:generate
```

`.env.example` is preconfigured for the Docker Compose services (`pgsql`, `redis`, `reverb`, `queue`, and `scheduler`).

3. Start the full stack:

```bash
docker compose up -d
```

This starts:

- `laravel.test` — HTTP API on `http://localhost` (port 80)
- `pgsql` — PostGIS database
- `redis` — cache, locks, and queue backend
- `reverb` — WebSocket server on `http://localhost:8080`
- `queue` — queue worker
- `scheduler` — auto-dispatch scheduler (`php artisan schedule:work`)

4. Run the database migrations:

```bash
docker compose exec laravel.test php artisan migrate --force
```

To load the experiment fixture data (1,000 agents, 100 customers × 3 addresses, 100 branches):

```bash
docker compose exec laravel.test php artisan db:seed --class=ExperimentSeeder --force
```

5. Verify the API is up:

```bash
curl http://localhost/up
```

All API endpoints are available under `http://localhost/api/...` (see [API Endpoints](#api-endpoints)). To run the load experiment, see [Load experiment results](#load-experiment-results).

#### Run the tests

The test suite uses the `testing` PostgreSQL database configured in `phpunit.xml`; the Compose PostgreSQL container creates it on first startup. Run the tests inside the app container so the Compose service hostnames resolve:

```bash
docker compose exec laravel.test php artisan test --compact
```

Or run Pest directly:

```bash
docker compose exec laravel.test vendor/bin/pest
```

Run a single file or filter:

```bash
docker compose exec laravel.test php artisan test --compact tests/Feature/Http/Controllers/DeliveryIndexTest.php
docker compose exec laravel.test vendor/bin/pest --filter="clocks an agent in"
```

### Core Features

- Delivery creation and updates.
- Agent clock in/out
- Near-real-time Agent location tracking
- Auto delivery assignment to nearest available trackers
- Multiple addresses per customer

### API Endpoints

**Authentication note:** All API endpoints except `POST /api/auth/login` require a Sanctum bearer token sent as `Authorization: Bearer <token>`. Unauthenticated requests receive `401`. Validation failures receive `422` with JSON validation errors. `POST /api/auth/logout` revokes the token used for the request. Reverb private-channel authorization also requires the bearer token and only authorizes `private-agents.{id}` channels owned by the authenticated user.

#### Authentication

- **`POST /api/auth/login`** *(public, throttled to 10 requests/minute per IP)*
  - Body: `email` (required, email), `password` (required, string), `device_name` (optional, string, max 255; defaults to `api`).
  - Response `200`:
    ```json
    {
      "token": "<sanctum plain-text token>",
      "token_type": "bearer",
      "user": { "...": "user attributes; password and remember_token hidden" }
    }
    ```
  - Invalid credentials return `422` with an `email` validation error.

- **`GET /api/auth/me`** *(authenticated)*
  - Returns the authenticated user as JSON.

- **`POST /api/auth/logout`** *(authenticated)*
  - Revokes the current personal access token.
  - Response `200`: `{"message": "Logged out."}`.

- **`POST /api/broadcasting/auth`** *(authenticated; also reachable at `POST /broadcasting/auth`)*
  - Used by Pusher/Reverb clients to authorize private-channel subscriptions.
  - Body: `socket_id` (string), `channel_name` (string, e.g. `private-agents.<agent-uuid>`).
  - Response `200`: `{"auth": "<signed channel auth>"}`; `403` if the user does not own that agent channel.

#### Deliveries

- **`GET /api/deliveries`** *(authenticated)*
  - Returns a JSON array of delivery objects (no pagination envelope; default `limit` is 15, max 100). Ordered by `created_at` descending by default, with `id` as a tie-breaker.
  - Query parameters:
    - `branch`: branch UUID.
    - `agent`: agent UUID.
    - `customer`: customer UUID.
    - `status`: `New`, `Assigned`, `PickedUp`, or `Delivered`.
    - `sort`: `created_at`.
    - `direction`: `asc` or `desc` (default `desc`).
    - `offset`: integer ≥ 0 (default `0`).
    - `limit`: integer 1–100 (default `15`).

- **`POST /api/deliveries`** *(authenticated)*
  - Body:
    - `customer_id` (required, UUID, existing customer).
    - `customer_address_id` (required, UUID, existing address belonging to `customer_id`).
    - `branch_id` (required, UUID, existing branch).
  - Creates the delivery with status `New` and generates its UUID.
  - Response `201` with the created delivery:
    ```json
    {
      "id": "<uuid>",
      "branch_id": "<uuid>",
      "customer_id": "<uuid>",
      "customer_address_id": "<uuid>",
      "agent_id": null,
      "status": "New",
      "assigned_at": null,
      "picked_up_at": null,
      "delivered_at": null,
      "created_at": "<timestamp>",
      "updated_at": "<timestamp>"
    }
    ```

- **`PUT|PATCH /api/deliveries/{delivery}`** *(authenticated)*
  - `{delivery}` is the delivery UUID.
  - Body accepts optional `customer_id`, `customer_address_id`, and `branch_id` (UUIDs referencing existing records; the address must belong to the customer). `status`, `agent_id`, and timestamp fields are ignored.
  - Only deliveries with status `New` can be updated; otherwise `422` with a `status` validation error.
  - Response `200` with the updated delivery (same shape as above).

#### Agents

- **`GET /api/agents`** *(authenticated)*
  - Returns a JSON array of agent objects (no pagination envelope; default `limit` is 15, max 100). The PostGIS `location` attribute is hidden in responses.
  - Query parameters:
    - `name`: case-insensitive substring match.
    - `phone`: substring match.
    - `status`: `Available`, `Busy`, or `ClockedOut`.
    - Bounding box: `west` (−180..180), `south` (−90..90), `east` (−180..180), `north` (−90..90) — all four required together, with `west < east` and `south < north`.
    - Point/radius: `lat` (−90..90), `long` (−180..180), `radius` (positive integer, meters) — all three required together.
    - `sort`: `last_location_updated` (sorts by `location_last_updated_at`, default direction `desc`) or `name` (default direction `asc`).
    - `direction`: `asc` or `desc`.
    - `offset`: integer ≥ 0 (default `0`).
    - `limit`: integer 1–100 (default `15`).
  - Filters can be combined. Agent create/show/update/delete endpoints are not implemented.

#### Utility endpoints

- **`GET /up`**: Laravel health check endpoint.
- **`GET /`**: returns the default welcome view.

### Data Model

The following image shows the data model used to represent the system in the Postgres DB.

![Database schema](public/images/database-schema.png)
### Software Design

Laid out upon the Layered Architecture with event-driven pieces:

- Infrastructure
    - Mostly managed by Laravel like Cache and Redis support facades and Eloquent for database access.
- Domain (Business logic) Layer
    - Includes AgentService, DeliveryService and query classes related to these 2 entities. Implements business logic handling application events and requests.
    - Used internal Laravel events for cleaner interaction between subdomains of the business logic.
    - Commands are split from Queries for better readability (CQRS)
- Application layer
    - HTTP API (Controllers, Requests, Resources, Middlewares) : Includes APIs for creating and updating deliveries. Logic never implemented in this layer, always delegates to the domain layer.
    - Websockets: Handlers for websockets messages coming from agent WS clients, as well as broadcast events to communicate with the agents when they're assigned.
    - A background job ran by a worker to automatically dispatch deliveries.


### System design

![System architecture](public/images/system-architecture.png)

The application is simply a clean monolith with internal modularity and layered architecture. The system consists of:

- The application (stateless, scalable)
- A Postgres instance
- A Redis instance (locks, jobs, cache)
- A Laravel Reverb server
- A worker and scheduler for the background auto-dispatching jobs.


### State machines

#### Delivery status

![Delivery status state machine](public/images/delivery-status-state-machine.png)

#### Agent status

![Agent status state machine](public/images/agent-status-state-machine.png)

### Load experiment results

The experiment tooling lives in `database/seeders/ExperimentSeeder.php`, `experiment-agent-client.mjs`, and `experiment-runner.mjs`. Run it with:

```bash
php artisan db:seed --class=ExperimentSeeder --force
node experiment-runner.mjs
```

Note: This experiment does **not** include the email/password login flow (`/api/auth/login`, which is throttled to 10/min per IP). The seeder pre-creates Sanctum tokens for each agent; those tokens are used for real `auth:sanctum` authentication and private-channel authorization through `/api/broadcasting/auth` before subscribing to `private-agents.{id}`.

Setup and workload:

- 1,000 agents (`agent+N@dms.test`, password `password`), 100 customers with 3 addresses each, 100 branches.
- 1,000 persistent WebSocket agent clients connected through Reverb.
- 2,000 deliveries created at 1 delivery every 300ms for a 10-minute creation window.
- Each agent picks up 5 seconds after assignment and delivers 5 seconds after pickup (10 seconds max assigned-to-delivered).
- Agents clock out after 10 deliveries, stay clocked out for 30 seconds, then clock back in.
- The run continues after the creation window until every delivery is delivered.

Results:

- Deliveries created: **2,000 / 2,000** (0 creation failures).
- Deliveries delivered: **2,000 / 2,000** (PASS).
- Failed jobs: **0**.
- Agent connections: **1,000 / 1,000**, **0 client errors**.
- Agent events: **2,000 assigned, 2,000 picked up, 2,000 delivered**.
- Clock cycle exercised: **1 clock-out and clock-in cycle**.
- Drain time after creation window stopped: **11.9s**.
- Total experiment duration: **612.4s**.
- `assigned → delivered`: p50 **10s**, p95 **11s**, p99 **11s**, max **11s**, min **10s**.
- `picked_up → delivered`: p99 **6s**.
- `created → assigned`: p99 **1s**.
- `created → delivered`: p99 **12s**.

Note: database timestamps use 1-second precision, so ~10s real intervals can be recorded as 10s or 11s depending on second boundaries. The runner's strict `p99 <= 10.5s` check therefore flagged the recorded 11s p99, while all 2,000 deliveries completed in the 10–11s recorded band with no failures or queue starvation.

### Trade-offs

- Choose monolith over microservices for simplicity (I honestly don't think it's a tradeoff since the monolith is already heavily scalable)
- Used websockets to better withstand live agent location pushes.

### Possible extension to current features

- Multiple deliveries per agent (it's supported in the data model but needs some thought on the status cycle of the agent)
- More CRUD APIs around the other models
- Fair distribution of deliveries if multiple agents are available.
- Currently all messages from the agents are handled in 1 queue. This can starve events other than location update when there's many of the location update events. Enhancing it would be splitting those messages on different queues, where there's a high priority queue for urgent events like PickedUp and Delivered, and another lower priority queue for location updates.

### P.S. Human/AI contribution ratio

- I used AI to add a couple of services quickly to the compose file (most of it was generated by Laravel Sail), also to implement repeatable features like Sanctum authentication.
- I also used it to implement test cases.
- AI implemented the index endpoints for deliveries and agents, including the controller actions, filter requests, query filtering/sorting/pagination, and their tests.
- AI reviewed the implementation and fixed several bugs, including listener wiring/duplicate discovery, pickup/delivered ownership and status validation, clock-in/out message handling, Redis lock TTLs, queue polling latency, the unique dispatch job interface, and database indexes on status fields.
- AI built the load experiment tooling (database seeder, Node.js agent WebSocket client, and experiment runner) and added README sections for API endpoints, Get Started, architecture/database/state-machine diagrams, experiment results, and the experiment authentication note.
- Other than the points above, the core domain logic and original implementation were hand coded in about 8h of work, including the original README :) .
