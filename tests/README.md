# Running the tests

From the repository root, install the dependencies and run the unit tests.
These tests use fake streams and don't require Docker.

```sh
composer install
vendor/bin/pest
```

## Dovecot integration tests

With Docker Compose installed, start the local Dovecot server and run the
integration suite. You don't need a hosted mailbox.

```sh
docker compose up -d --wait dovecot
vendor/bin/pest --testsuite Integration
```

The default settings in [phpunit.xml](../phpunit.xml) connect to Dovecot
on `127.0.0.1:5993`. If that port is in use, run `export MAILBOX_PORT=5994`
in the same shell before starting the server and running the tests.

Each test creates and removes its own folders, so you can rerun the suite
without restarting Dovecot. When you're done, remove the container and its
test mail.

```sh
docker compose down --volumes
```
