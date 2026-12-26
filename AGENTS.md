<!--
Copyright (c)  MageLens
SPDX-License-Identifier: Elastic-2.0
License: see LICENSE in the repository root.
-->

# Work on MarkoLens

## Principle of least astonishment

[MageLens/MageLens](https://github.com/MageLens/MageLens) is the source of truth for shared behavior. A developer moving from MageLens should be able to predict which application and tests a command will run, what changes it will make, how it signals failure and where to find the results.

Before changing a shared workflow, check the equivalent `compose/` code, documentation and tests in MageLens. Match its command names, flags, defaults, test selection, exit codes, report paths, navigation and metric units. For example, a JavaScript line with two statements and one hit counts as one line reached and one of two statements covered. Keep those units distinct.

Use the versioned [MageLens/Core](https://github.com/MageLens/Core) implementation for shared behavior. If a capability is missing, establish the expected behavior in MageLens and extract it into Core. Keep framework-specific setup and probes in this adapter.

Keep Marko bootstrapping, Twig and Latte loaders and the external test server in MarkoLens. Make the active target clear. A command for a user’s application must never silently run a previous demo. For an external session, distinguish cumulative coverage from a fresh run and report unavailable test outcomes explicitly.

For each change, test the same input and expected result as MageLens, including a failure case. If the framework requires a difference, explain it in the command help or documentation and cover it with a regression test. Preserve existing installations and report readers when aligning behavior.

See the [Compose guide](compose/README.md) for application and demo commands and [testing instructions](tests/README.md) for repository checks.
