<img src=".github/logo.png" align="right" width="128" alt="BlockBuilder logo">

# BlockBuilder

[![Build](https://github.com/newlandpe/BlockBuilder/actions/workflows/build.yml/badge.svg)](https://github.com/newlandpe/BlockBuilder/actions/workflows/build.yml)

An Axolotl-PM (API 5) plugin that builds structures from JSON. Tested on Axolotl-PM 5.53.0.

## Features

- **JSON Structure Plans:** Build structures from declarative JSON files using `box`, `walls`, `set`, `gable`, and `roof` operations with optional block metadata.
- **Pre-Build Validation:** Validate JSON syntax, block names, coordinates, world bounds, and size limits with `/bb check` before any world changes are made.
- **Throttled Building:** Populate required chunks and place blocks across server ticks at a configurable `blocks-per-tick` rate, with support for `/bb cancel`.
- **Undo Support:** Revert the most recent build in memory with `/bb undo`.
- **Block Aliases:** Map custom block names in `config.yml` alongside built-in handling for potted plants and wall banners.
- **Localization:** Includes English and Ukrainian translations powered by `libLanguage`.

## Installation
Place `BlockBuilder.phar` in `plugins/`, start the server, and put JSON files in
`plugin_data/BlockBuilder/builds/`. GitHub Actions builds the PHAR
(`newlandpe/pmmp-phar-action`).

## Commands & Permissions

| Command | Permission | Default | Description |
| --- | --- | --- | --- |
| `/bb list` | `blockbuilder.command` | `op` | List files. |
| `/bb check <file>` | `blockbuilder.command` | `op` | Validate without building. |
| `/bb build <file> [x y z [world]]` | `blockbuilder.command` | `op` | Build (uses `origin` when coordinates are omitted). |
| `/bb here <file>` | `blockbuilder.command` | `op` | Set `origin` to the block under the player. |
| `/bb cancel` | `blockbuilder.command` | `op` | Cancel the build. |
| `/bb undo` | `blockbuilder.command` | `op` | Undo the last build. |

Undo data is kept in memory until restart; container contents are not restored.

## JSON format
    { "origin": [0, 64, 0], "ops": [ ... ] }

`origin` is optional (defaults to `[0, 64, 0]`). Operation coordinates are integers relative to it.
Operations run in order; later ones overwrite earlier ones. `air` clears blocks.

| Operation | Fields | Result |
|---|---|---|
| `box` | `b`, `from`, `to` | Filled cuboid, inclusive bounds |
| `walls` | `b`, `from`, `to` | Four side walls |
| `set` | `b`, `at: [[x,y,z], ...]` | Individual blocks |
| `gable` | `b`, `from`, `to`, `axis` | Gable: each layer is one block narrower on both sides |
| `roof` | `b` (ridge), `stairs`, `from`, `to`, `axis` | Gabled roof |

`axis` (`x` or `z`, defaults to `z`) is the direction of the roof ridge.

### `meta` (optional object)
| Key | Values |
|---|---|
| `facing` | north, south, east, west, up, down |
| `half` | Doors: lower, upper; stairs and trapdoors: bottom, top |
| `open` | true, false |
| `type` | Slabs: bottom, top, double |
| `axis` | Logs: x, y, z |
| `hanging` | Lanterns: true, false |
| `persistent` | Leaves: true, false |
| `text` | Signs: up to 4 lines |

Block names must be recognized by the server (as in `/give`), with or without the `minecraft:` prefix.
Additional aliases can be configured in `config.yml` → `aliases`. An unknown block or invalid value
stops the build before any world changes are made; an unsupported `meta` key produces a warning.

## Example renders

These views show a structure built from a JSON plan with BlockBuilder.

<p align="center">
  <img src="assets/renders/newland-spawn-front.png" alt="Front render of the NewLand spawn" width="49%">
  <img src="assets/renders/newland-spawn-isometric.png" alt="Isometric render of the NewLand spawn" width="49%">
</p>

## Contributing

Contributions are welcome and appreciated! Here's how you can contribute:

1. Fork the project
2. Create your feature branch (`git checkout -b feature/AmazingFeature`)
3. Commit your changes (`git commit -m 'Add some AmazingFeature'`)
4. Push to the branch (`git push origin feature/AmazingFeature`)
5. Open a Pull Request

Please make sure to update tests as appropriate and adhere to the existing coding style.

## License

This project is licensed under the CSSM Unlimited License v2.0 (CSSM-ULv2). Please note that this is a custom license. See the [LICENSE](LICENSE.md) file for details.
