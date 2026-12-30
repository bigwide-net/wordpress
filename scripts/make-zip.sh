#!/bin/sh
# Makes bigwide.zip, for Plugins → Add New → Upload Plugin.
set -e
cd "$(dirname "$0")/.."
rm -f bigwide.zip
zip -qr bigwide.zip bigwide -x '*.DS_Store'
echo "bigwide.zip"
