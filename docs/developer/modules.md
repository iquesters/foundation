# Modules (Developer Documentation)

## Overview

The system follows a modular architecture using `iquesters/*` packages integrated into a Laravel host application.

---

## Architecture

* Laravel acts as host application
* Modules provide actual functionality
* Loaded via Composer auto-discovery

---

## Host Responsibilities

* Bootstrapping Laravel
* Registering dependencies
* Providing base routing
* Running local seeders

---

## Installed Modules

### Foundation

Core system framework, job handling, module registration

### User Interface

UI rendering, schema-driven forms and tables

### User Management

Authentication, roles, permissions

### Organisation

Organisation and team hierarchy

### Integration

External system integration + jobs

### Help Support

Documentation and help center

### Dev

Development tools and diagnostics

---

## Module Loading Flow

1. Composer installs package
2. Service provider boots module
3. Seeder registers module
4. Metadata stored in DB
5. Features become available

---

## Seeders

Modules provide their own seeders:

* FoundationSeeder
* UserManagementSeeder
* etc.

Local seeders:

* QueueSeeder
* WorkflowSeeder

---

## Someone Else's Account

A module can name a person by email or mobile number, e.g. an organiser adding crew to an event. user-management finds the account or makes one that is not verified:

```php
use Iquesters\Foundation\Support\Accounts;

if (Accounts::available()) {                          // false without iquesters/user-management
    $user = Accounts::invite($contact, $name);        // InvalidArgumentException: what is wrong, in words for the form
}
Accounts::maskedAddress($user);                        // "ra**@gmail.com", for a list
Accounts::isVerified($user);                           // has signed in with that address
```

Call it in the transaction of your own save: undone together. Nobody is told; send your own message.

---

## Notes

* Business logic resides in packages
* Local app acts as container
* Highly scalable architecture

---
