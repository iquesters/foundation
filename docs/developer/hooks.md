# Hooks and Messages

## Hooks
A module says that something happened, in one line. It needn't know who listens.

```php
use Iquesters\Foundation\Support\Hook;

Hook::fire('event.registration.cancelled', $registration, ['by' => 'organiser']);
```

Whoever wants to know listens, in its service provider's `boot()`:

```php
Hook::listen('event.registration.cancelled', function ($registration, array $data, string $hook) {
    // …
});
Hook::listen('*', fn ($subject, array $data, string $hook) => /* every hook */);
```

- **After the change is saved:** listeners hear it once the outermost transaction committed. A change that is undone is never heard.
- **A listener that fails** is logged. It stops neither the page nor the other listeners.
- **Nobody listens:** nothing happens.
- **The name** says what happened: `{module}.{what}.{happened}`. `$data` has what the record doesn't say, e.g. who did it or the old value.

## Messages
The messages people get are declared once, in the service provider's `boot()`, with the hook that sends them:

```php
use Iquesters\Foundation\Support\Messages;

Messages::declare('event.registration.cancelled_by_organiser', [
    'on' => 'event.registration.cancelled',
    'when' => fn ($registration, array $data) => $data['by'] === 'organiser',
    'to' => fn ($registration) => ['email' => …, 'phone' => …, 'name' => …, 'user_id' => …],
    'values' => fn ($registration) => ['name' => …, 'event' => …],
    'label' => 'Registration cancelled (by the organiser)',
    'description' => 'An organiser cancelled someone\'s registration.',
    'variables' => ['name' => 'Name', 'event' => 'Event'],
    'sample' => ['name' => 'Rahul Sen', 'event' => 'Annual Meet'],
    'email' => ['subject' => '…', 'body' => '…'],
    'short' => ['text' => '…', 'link' => '{{event_url}}'],
]);
```

iquesters/notifications listens to every hook and sends the messages declared for it. Without it nothing is sent and nothing breaks, so a module doesn't ask whether it is installed.

| Setting | What |
|---|---|
| `on` | The hook, or several |
| `when` | Send it? Left out: always |
| `to` | One person, or a list of a few (e.g. the admins). Left out: the module sends it with `Notifications::send()` |
| `everyone` | `true`: to hundreds of people. `to` gives them one after another (a generator). Sent only through a queue |
| `values` | The values for the wording. Gets the person as its third argument |
| `organisation` | Whose message it is (an id). Left out: the subject's `organisation_id` |
| `ref` | The record it is about. Left out: the subject |
| `module`, `label`, `description` | For the settings screen |
| `variables`, `sample` | What the wording may use, and an example for the preview |
| `default` | The channels that are on until an organisation changes them. Left out: `['email']` |
| `recommended` | Channels marked *Recommended* on the settings screen |
| `email` | `subject` and `body` |
| `short` | One line (`text`) and a `link`, for every other channel |
| `required` | Can't be switched off |
| `platform` | The app's own message, not an organisation's |
| `secret` | Variables never kept in the log |

A setting that isn't in this list is refused, so a typing mistake shows at once.
