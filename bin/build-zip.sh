#!/usr/bin/env bash
# Builds an installable plugin archive: build/sd-on-chat-<version>.zip
set -euo pipefail
cd "$(dirname "$0")/.."
version=$(sed -n 's/^ \* Version: *//p' sd-on-chat.php | head -1)
rm -rf build && mkdir -p build/sd-on-chat
cp -r sd-on-chat.php uninstall.php readme.txt LICENSE includes assets languages build/sd-on-chat/
(cd build && zip -qr "sd-on-chat-${version}.zip" sd-on-chat)
echo "build/sd-on-chat-${version}.zip"
