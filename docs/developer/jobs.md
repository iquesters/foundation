# Jobs (Developer Documentation)

## Overview

The system uses Laravel queues along with a custom Foundation job abstraction to manage asynchronous task execution.

---

## Job Architecture

Jobs exist in three forms:

1. Laravel queue jobs (`jobs`, `failed_jobs`, `job_batches`)
2. Custom queue definitions (`queues`, `queue_metas`)
3. Workflow job metadata (`workflow_metas`)

---

## Base Job Class

All platform jobs extend a shared base:

* `BaseJob`

### Features:

* Implements `ShouldQueue`
* Standardized lifecycle:

  * `beforeHandle()`
  * `process()`
  * `afterHandle()`
  * `onRetry()`
  * `onFailure()`
* Automatic queue naming
* Logging and response handling

---

## Example Job

### SyncVectorJob

* Sends vector sync payloads to external API
* Logs request/response
* Stores response in `vector_responses`

---

### RecordHistoryJob

Writes the history of a save through the entity API or a business entity (see *History* in `entity-api.md`): the activity log entries and the module's own history records, all or nothing, and once also when it runs twice. Only a change of a history record that is there already is written again, see `change()` in `entity-api.md`.

* It is in the normal queue (`default`), not in a queue of its own as with `BaseJob`.
* **A worker must serve that queue** (`php artisan queue:work`), else the history waits there. With `QUEUE_CONNECTION=sync` it is written during the request.
* With `QUEUE_CONNECTION=database` on the app's own database the job is saved in the same transaction as the record, so the `jobs` table must exist. With another queue it is sent after the commit; if that fails, the save stays and the log has an error.
* 3 tries, after 10 and 60 seconds. After that it is in `failed_jobs` and `queue:retry` writes it later, with the person and the time of the save.

---

## Job Registration

Jobs are auto-registered via:

* `BaseSeeder`

### Behavior:

* Scans `src/Jobs`
* Registers jobs in `queues`
* Adds default metadata:

  * `max_workers = 2`
  * `max_tries = 3`
  * `timeout = 120`

---

## Queue Seeder

Custom queues are defined in:

* `QueueSeeder`

These may include job names without implementations.

---

## Workflow Jobs

Defined in:

* `WorkflowSeeder`

Stored as metadata, not necessarily implemented classes.

---

## UI & Management

Routes provide:

* Job listing
* Failed jobs
* Queue management
* Worker control

---

## Observations

* Few concrete jobs exist currently
* Workflow jobs may not map to actual classes
* System supports scalable job architecture

---
