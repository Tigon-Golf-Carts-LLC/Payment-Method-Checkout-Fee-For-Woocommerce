#!/usr/bin/env bash
# Build a WordPress-installable zip from the current HEAD.
# Output: payment-method-checkout-fee-for-woocommerce.zip
# Respects .gitattributes export-ignore rules.
set -euo pipefail

SLUG=payment-method-checkout-fee-for-woocommerce
HERE="$(cd "$(dirname "$0")" && pwd)"
BUILD="$HERE/build"

rm -rf "$BUILD" "$HERE/$SLUG.zip"
mkdir -p "$BUILD/$SLUG"

# git archive emits a tar of HEAD with export-ignore honored.
git -C "$HERE" archive --format=tar HEAD | tar -x -C "$BUILD/$SLUG"

cd "$BUILD"
zip -r "$HERE/$SLUG.zip" "$SLUG" >/dev/null

rm -rf "$BUILD"
echo "Built $HERE/$SLUG.zip"
