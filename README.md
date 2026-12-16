# graftcode-gateway-sdk

This package provides SDK for Graftcode Gateway.

Requirements:

- PHP FFI extension enabled

Starting GG:

- `GraftcodeGateway::start()` runs PHP callbacks on GG worker threads, so it works only on thread-safe PHP (ZTS). On non-thread-safe PHP (`PHP_ZTS` false) it throws a `RuntimeException`: use `GraftcodeGateway::startPolling()` (callbacks run on your thread in `poll()` and `waitForExit()`) or `GraftcodeGateway::run()`.
- `GraftcodeGateway::handleMcp()` (GG started with `--singleRequest`) works after `start()` on ZTS PHP; on non-ZTS PHP start GG with `startPolling()`.

See the repository README for `handleMcp` and for `GRAFTCODE_GATEWAY_NATIVE_DIR`.
