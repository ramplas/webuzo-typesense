# Typesense for Webuzo

[![Tests and release](https://github.com/ramplas/webuzo-typesense/actions/workflows/release.yml/badge.svg)](https://github.com/ramplas/webuzo-typesense/actions/workflows/release.yml)

[Español](README.es.md)

Install, update, back up and manage [Typesense](https://typesense.org) from the [Webuzo](https://webuzo.com) admin panel.

![General screen of the plugin, with statistics, connection details and the last backup](docs/general-en.png)

> [!IMPORTANT]
> Before installing or updating on a production server, make sure you have a recent backup of the server. Searches stop
> while Typesense updates, restarts or creates a backup, so choose a quiet time.

## Features

- **One-step install** of the latest stable version as a system service, reachable only from the server itself.
- **Updates on request**, with an automatic backup and a return to the previous version if something fails.
- **Backups** that you create, restore and delete from the panel.
- **Limited keys** per application, to search only or to read and write, with optional expiration.
- **Collections, search and synonyms**: edit schemas, try queries and manage synonym sets.
- **Memory** use and limits, so Typesense does not leave the server without RAM.
- **Statistics and log** of the service.
- **English and Spanish** interface.

## Requirements

- Webuzo 4.9.3 or later (check it with `webuzo -v`)
- Linux with systemd, x86_64 or aarch64, and glibc 2.30 or later, such as AlmaLinux 9 or Rocky Linux 9
- Local ports 8107 and 8108 free
- 1 GB free in `/opt` and HTTPS access to GitHub and dl.typesense.org
- At least 2 vCPUs, and an SSD is recommended
- Enough free RAM for the whole index: see [Memory](#memory)

## Installation

1. Download `typesense-X.Y.Z.zip` from the [latest release](https://github.com/ramplas/webuzo-typesense/releases/latest).
2. In Webuzo, open **Plugins > Installed Plugins > Add New** and upload it.
3. Activate the plugin. The installation starts by itself, and **Typesense** appears in the admin menu.

> [!NOTE]
> Do not use **Source code (zip)** or **Code > Download ZIP**: their folder has another name, and the plugin must be
> in one named `typesense`.

## Memory

> [!WARNING]
> Typesense keeps the whole index in RAM and has no maximum by default. If the server runs out of memory, Linux may close
> Typesense, MySQL or any other process, and your sites or Webuzo may stop responding.

### How much you need

According to the [Typesense requirements](https://typesense.org/docs/guide/system-requirements.html), with no data it uses about 20 MB. From there:

| Data | Approximate RAM |
| --- | --- |
| Fields you search, filter or sort by | 2 to 3 times its size |
| Fields that are not indexed | None, they stay on disk |
| Vectors | 7 bytes × dimensions × records |
| Built-in embedding models | 2 to 6 GB more |

For example, 1 GB in those fields needs 2 to 3 GB of RAM. Add what Webuzo, MySQL and your sites already use.

### Prevent it

Check the free RAM with `free -h` before importing a lot of data, and index only the fields you search, filter or sort by.

**General > Memory** shows what the server and Typesense use, and **Memory limits** sets two things. Saving them restarts
Typesense if it is running.

| Limit | What it does |
| --- | --- |
| **Reject new data when memory is low** | When the server has less than about 500 MB free, writes fail with `OUT_OF_MEMORY`. Searching and deleting still work. On by default in new installations |
| **Maximum for Typesense** | Optional. If Typesense reaches it, Linux closes it and searches stop, but MySQL and Webuzo keep running |

- The protection counts the memory of the whole server and does not limit what is already loaded. 500 MB is the most
  [Typesense reserves](https://typesense.org/docs/30.2/api/server-configuration.html), whatever the percentage. It also blocks creating keys until there is room.
- Typesense does not know its maximum, so it does not reject data when it gets close: the panel warns from 85%. Leave
  room for the index to grow.
- If Typesense does not start with the new limits, the previous ones are restored.
- In installations from before this option, press **Check for updates** once to see the memory and the limits.

### If the server runs out of memory

1. Stop Typesense over SSH as root. Its data stays on disk, but searches stop working:

   ```sh
   systemctl stop typesense-server
   ```

2. Confirm the cause. If this shows nothing, the problem may be another one:

   ```sh
   journalctl -k | grep -i "out of memory"
   ```

3. If the Webuzo panel does not come back, restart it with `service webuzo restart`.
4. Add RAM or free some from other services **before** starting Typesense: it loads the whole index again.
5. Once it is running, delete the collections you do not need and stop indexing the fields you do not search.

## Connect an application

Typesense listens on `http://127.0.0.1:8108`. In **Keys**, create one key per application and copy it: it is shown
only once, for 10 minutes at most. For a key that can write, the panel also prepares the `.env` lines for Laravel Scout.

Only a search-only key may reach the browser. The admin key is in `/etc/typesense/env`, readable only by root,
and gives full control.

## Good to know

- **Updates.** New versions are checked every night. Nothing is updated unless you ask for it.
- **Startup.** Typesense rebuilds the index in memory. With a lot of data this can take a while.
- **Backups.** The service stops while the data is copied. Backups are never deleted automatically, so watch
  the space in `/var/backups/typesense`.
- **Keys and backups.** Keys are part of the data. Restoring a backup also brings back the keys from that date,
  including any that were revoked afterwards.
- **Schemas.** Changing a schema makes writes to that collection wait until it finishes.
- **Synonyms.** They live in sets linked to collections. Deleting and recreating a collection loses the link
  unless it is in its schema.

## Security

- Changes are made by root. The panel itself reads with an internal read-only key, stored in
  `/opt/typesense/panel/panel-key.json` and readable only by root and the panel.
- Keys never travel in command lines, messages or task names.
- Typesense does not publish SHA-256 sums. The plugin checks the MD5 included in the download, which detects
  damage; authenticity depends on HTTPS.
- Typesense runs as its own user, without privileges or access to devices, and can only write to
  `/var/lib/typesense` and its private temporary folder. If you installed the plugin before 0.2.0, press **Restart**
  once to apply this. If Typesense does not start that way, the previous configuration is restored.
- A service file you edited by hand is not changed. To allow another folder, for example for snapshots, run
  `systemctl edit typesense-server`, add these lines and restart Typesense:

  ```ini
  [Service]
  ReadWritePaths=/path/to/folder
  ```

## Command line

Run as root:

```sh
/usr/local/emps/bin/php /usr/local/webuzo/cli.php --typesense-check
```

| Option | What it does |
| --- | --- |
| `--typesense-check` | Refreshes the status and looks for a new version |
| `--typesense-upgrade` | Updates Typesense |
| `--typesense-start`, `--typesense-stop`, `--typesense-restart` | Controls the service |
| `--typesense-backup` | Creates a backup |
| `--typesense-restore=ID` | Restores a backup |
| `--typesense-delete-backup=ID` | Deletes a backup |
| `--typesense-uninstall=typesense` | **Deletes everything, without asking** |

## Uninstall

Deactivating the plugin stops the service and keeps everything. To remove it for good:

1. In **Uninstall**, delete Typesense. This removes the service, data, backups, keys and system user,
   **with no way to recover them**.
2. Deactivate the plugin in **Plugins > Installed Plugins**.
3. Delete it there. If Webuzo has no such option, run as root:

   ```sh
   rm -rf /usr/local/webuzo/plugins/typesense
   ```

## Translate

Copy `lang/es.php`, translate it and add the language in `lib/i18n.php`. The English text is the key, so anything
left untranslated is shown in English. The code must stay compatible with PHP 7.4, the version Webuzo 4.9.3 uses.

## License

Developed by [Ramplas](https://github.com/ramplas) under the [MIT license](LICENSE).

Typesense is a separate program under [GPL-3.0](https://github.com/typesense/typesense/blob/main/LICENSE.txt). The plugin
downloads it from its official site and does not include it. This plugin is not affiliated with Typesense or Webuzo.
