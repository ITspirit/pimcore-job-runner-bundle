# Third-party code in the Studio plugin archive

The Studio plugin archive (`build-dist/build-<hash>.zip`) is built from `assets/studio` and contains
code of the following packages (the PHP dependencies are installed by Composer and not part of this
repository). All are licensed under the MIT license; their copyright notices are kept in the
`*.LICENSE.txt` files of the archive and in the packages themselves.

| Package | License | Copyright |
|---|---|---|
| [react](https://github.com/facebook/react) (incl. `react/jsx-runtime`) | MIT | Meta Platforms, Inc. and affiliates |
| [cronstrue](https://github.com/bradymholt/cRonstrue) | MIT | Brady Holt |
| [@module-federation/runtime](https://github.com/module-federation/core) and its `runtime-core`, `sdk`, `error-codes` | MIT | ScriptedAlchemy LLC (Zack Jackson) and contributors |
| [@rsbuild/core](https://github.com/web-infra-dev/rsbuild) (module loader runtime) | MIT | Rspack contributors |

React DOM and the Pimcore Studio UI are provided by Pimcore Studio at runtime and not bundled.

The complete list of dependencies with versions is the npm SBOM attached to each release
(`job-runner-studio-plugin.cdx.json`).
