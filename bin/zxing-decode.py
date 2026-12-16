#!/usr/bin/env python3
"""Decode barcodes from an image using zxing-cpp. Outputs JSON to stdout."""
import json
import sys

from PIL import Image
import zxingcpp

if len(sys.argv) < 2:
    print("Usage: zxing-decode.py <image-path>", file=sys.stderr)
    sys.exit(2)

img = Image.open(sys.argv[1])
barcodes = zxingcpp.read_barcodes(img)

result = [{"symbology": str(b.format), "data": b.text} for b in barcodes]
print(json.dumps(result))
