# Web Mode

SurfacePHP has two application models:

- **Native Mode:** PHP components are rendered by Rust/NSH without a
  browser engine.
- **Web Mode:** an existing PHP website retains its HTML, CSS and JavaScript
  and runs in the operating system's WebView. Its PHP backend runs locally
  with the bundled PHP interpreter, rather than requiring a remote server.

On Linux, Web Mode uses the installed WebKitGTK system library, not Electron
or a Chromium binary bundled with each application.

The Linux SDK checks the Web launcher and PHP CLI dependencies at build
time. When both run independently of `libphp.so`, a Web export with no
native plugin libraries omits the embedded interpreter. Hybrid applications
retain it for the native screen. The live reload helper stays in the SDK.

## Wrap an existing project

```sh
surface init --web .
surface build . ../my-app.surface
```

The wrapper detects the PHP front controller and framework, writes a
`surface.web.json` configuration, and can open the application immediately.
Use `--prepare` to generate the configuration without opening a window.

The original views, controllers and frontend are not rewritten. Laravel
Blade, Symfony Twig, and JavaScript frontends can use their existing HTTP
routes, sessions, POST requests and static assets. Frontend assets must be
built for production before packaging; a running Vite development server
is not a portable application dependency.

Composer dependencies must already be installed. Application-specific
databases, queues, external services, environment variables and writable
directories may require configuration. The wrapper does not automatically
transplant a production database or include local `.env` secrets.

## Local backend boundary

The local PHP server listens only on an ephemeral loopback port. The
launcher establishes a per-launch access token for the WebView, and the
router validates access before serving the application. Top-level WebView
navigation is restricted to the application's own origin.

Web Mode is intended for trusted projects. Keep the router and the bundled
PHP server local. The launcher stops the server when the application exits.

## Native PHP calls on Linux

Web and Hybrid projects can allow individual operations in `surface.web.json`.
The default list is empty. For example, install `device` with
`surface plugin add device` in the project, then add this top-level field:

```json
"native": ["device.info"]
```

The PHP front controller can then read the platform:

```php
require getenv('SURFACE_AUTOLOAD');
require dirname(__DIR__) . '/vendor/autoload.php';
$platform = \Surface\Device\Device::info()['platform'];
```

Use a `public/index.php` entry for this example. The PHP server forwards
calls over a private Unix socket. There is no browser plugin endpoint.
Limit the list to the exact operations your backend uses and authorize
requests in your application before invoking them. Calls outside the list
raise `Surface\NativePluginException` when the bridge is active. With an
empty list, the host function is unavailable.

For operations returning a pending `NativeRequest`, also allow that plugin's
`poll` route (for example `files.open`, `files.poll`, `files.read` and
`files.close`). Collect the request with `poll()` before calling `result()`.
Bound the wait: waiting for a chooser in the front controller keeps the local
server busy. Prefer a native screen for lengthy interactive workflows. Test
both shutdown paths with `python3 tests/web-plugins.py /path/to/surface report`.

Android requires a separate WebView host and bundled PHP HTTP backend.
Other platforms need their respective system WebView integrations.
