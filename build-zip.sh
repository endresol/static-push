#!/bin/sh
# Builds dist/static-push-<version>.zip for Plugins > Add New > Upload Plugin.
set -e
cd "$(dirname "$0")"
v=$(sed -n 's/^ \* Version: *//p' static-push/static-push.php)
mkdir -p dist
rm -f "dist/static-push-$v.zip"
zip -qrX "dist/static-push-$v.zip" static-push -x '*.DS_Store'
echo "dist/static-push-$v.zip"
