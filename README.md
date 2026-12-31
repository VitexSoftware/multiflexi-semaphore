# MultiFlexi Semaphore

MultiFlexi credential prototype for [Semaphore UI](https://semaphoreui.com/) REST API.

Provides the `Semaphore` credential prototype with two fields:

| Keyword           | Type     | Description                                             |
|-------------------|----------|---------------------------------------------------------|
| `SEMAPHORE_URL`   | url      | Semaphore UI base URL (without `/api`), e.g. `https://semaphore.proxy.spojenet.cz` |
| `SEMAPHORE_TOKEN` | password | Semaphore API token (Bearer), from Semaphore UI → user → API keys |

## Usage

This package also ships the `MultiFlexi\Action\Semaphore` action (installed into
`/usr/share/php/MultiFlexi/Action/`, auto-discovered by MultiFlexi). It uses a
credential of this prototype to trigger a Semaphore task:

```
POST {SEMAPHORE_URL}/api/project/{project_id}/tasks
Authorization: Bearer {SEMAPHORE_TOKEN}
{"template_id": <id>, "environment": "{...json string...}"}
```

Configure the action on a RunTemplate in MultiFlexi (`actions.php`): select the Semaphore
credential, project ID and template ID. When the job finishes (mode `success`), the
Semaphore template is launched with the job environment forwarded (`EVENT_*` variables
from event rules are always included). No task is launched when a forwarded value contains
Jinja template markers (`{{`, `{%`, `{#` or `#jinja2:`).

## Semaphore Run application

`multiflexi-semaphore-run` launches a template, waits for it and fails when the playbook fails.

* Values of `EVENT_*` and `SEMAPHORE_EXTRA_VARS` containing `{{`, `{%`, `{#` or `#jinja2:` are refused (exit code 4).
* If an unfinished task with the same template and variables exists, the script waits for it instead of launching another one. Dry runs and adjusted launches are not reused.
* After `SEMAPHORE_TIMEOUT` seconds the script stops the task it launched (exit code 2). A reused task is left running.
* Set `SEMAPHORE_SHOW_OUTPUT=true` to copy the last 40 lines of playbook output to the job log. The output may contain secrets.

## Installation

```shell
sudo apt install lsb-release wget
echo "deb http://repo.vitexsoftware.com $(lsb_release -sc) main" | sudo tee /etc/apt/sources.list.d/vitexsoftware.list
sudo wget -O /etc/apt/trusted.gpg.d/vitexsoftware.gpg http://repo.vitexsoftware.cz/keyring.gpg
sudo apt update
sudo apt install multiflexi-semaphore multiflexi-semaphore-ui
```

The postinst runs `multiflexi-cli credential-prototype:sync`, which registers the
prototype in the MultiFlexi database.
