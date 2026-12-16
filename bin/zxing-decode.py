#!/usr/bin/env python3
"""Decode barcodes from an image using zxing-cpp. Outputs JSON to stdout.

Allowed symbologies: CODE-39 (order number), DataMatrix, EAN-13, EAN-8,
CODE-128 (products).

With --preprocess, runs two internal passes concurrently and merges results:
  0. Original image
  1. Adaptive threshold (fast local contrast via BoxBlur) — recovers codes
     under uneven lighting or low contrast.
"""
import argparse
import json
import sys
from concurrent.futures import ThreadPoolExecutor

from PIL import Image, ImageChops, ImageFilter
import zxingcpp

ALLOWED_FORMATS = ("DataMatrix", "EAN-13", "EAN-8", "CODE-39", "CODE-128")

FORMAT_MAP = {
    "DataMatrix": zxingcpp.BarcodeFormat.DataMatrix,
    "EAN-13": zxingcpp.BarcodeFormat.EAN13,
    "EAN-8": zxingcpp.BarcodeFormat.EAN8,
    "CODE-39": zxingcpp.BarcodeFormat.Code39,
    "CODE-128": zxingcpp.BarcodeFormat.Code128,
}


def parse_formats(formats_str):
    combined = None
    for name in formats_str.split(","):
        name = name.strip()
        fmt = FORMAT_MAP.get(name)
        if fmt is None:
            allowed = ", ".join(ALLOWED_FORMATS)
            print(
                f"Format not allowed: {name} (allowed: {allowed})",
                file=sys.stderr,
            )
            sys.exit(2)
        combined = fmt if combined is None else combined | fmt
    return combined


def decode_image(img, formats=None):
    kwargs = {}
    if formats is not None:
        kwargs["formats"] = formats
    return zxingcpp.read_barcodes(img, **kwargs)


def adaptive_threshold(gray, radius=40):
    blur = gray.filter(ImageFilter.BoxBlur(radius))
    diff = ImageChops.subtract(gray, blur, scale=1, offset=128)
    return diff.point(lambda p: 255 if p > 128 else 0)


def barcode_to_dict(barcode):
    pos = barcode.position
    return {
        "symbology": str(barcode.format),
        "data": barcode.text,
        "position": {
            "topLeft": {"x": pos.top_left.x, "y": pos.top_left.y},
            "topRight": {"x": pos.top_right.x, "y": pos.top_right.y},
            "bottomRight": {"x": pos.bottom_right.x, "y": pos.bottom_right.y},
            "bottomLeft": {"x": pos.bottom_left.x, "y": pos.bottom_left.y},
        },
    }


def barcode_center(barcode):
    pos = barcode.position
    corners = [pos.top_left, pos.top_right, pos.bottom_right, pos.bottom_left]
    cx = sum(c.x for c in corners) / 4
    cy = sum(c.y for c in corners) / 4
    return cx, cy


def barcode_size(barcode):
    pos = barcode.position
    dx = pos.top_right.x - pos.top_left.x
    dy = pos.top_right.y - pos.top_left.y
    return max((dx * dx + dy * dy) ** 0.5, 50)


def collect(barcodes, seen):
    for barcode in barcodes:
        base_key = f"{barcode.format}|{barcode.text}"

        # Check if this is a physically distinct barcode (same content, different location)
        if base_key in seen:
            existing = seen[base_key]
            if isinstance(existing, list):
                entries = existing
            else:
                entries = [existing]

            cx, cy = barcode_center(barcode)
            min_dist = barcode_size(barcode)
            is_duplicate = False

            for entry in entries:
                epos = entry["position"]
                ecx = sum(epos[c]["x"] for c in ["topLeft", "topRight", "bottomRight", "bottomLeft"]) / 4
                ecy = sum(epos[c]["y"] for c in ["topLeft", "topRight", "bottomRight", "bottomLeft"]) / 4
                dist = ((cx - ecx) ** 2 + (cy - ecy) ** 2) ** 0.5
                if dist < min_dist:
                    is_duplicate = True
                    break

            if not is_duplicate:
                entries.append(barcode_to_dict(barcode))
                seen[base_key] = entries
        else:
            seen[base_key] = barcode_to_dict(barcode)


parser = argparse.ArgumentParser()
parser.add_argument("image", help="Path to the image file")
parser.add_argument(
    "--formats",
    help="Comma-separated allowed formats",
)
parser.add_argument(
    "--preprocess",
    action="store_true",
    help="Also decode an adaptive-threshold variant and merge results",
)
args = parser.parse_args()

# Normalise to RGB so PIL filters work for RGBA/RGB inputs (e.g. sample_006).
img = Image.open(args.image).convert("RGB")
requested_formats = parse_formats(
    args.formats if args.formats else ",".join(ALLOWED_FORMATS)
)
seen = {}

if args.preprocess:
    adaptive = adaptive_threshold(img.convert("L"))
    with ThreadPoolExecutor(max_workers=2) as executor:
        original_future = executor.submit(decode_image, img, requested_formats)
        adaptive_future = executor.submit(decode_image, adaptive, requested_formats)
        collect(original_future.result(), seen)
        collect(adaptive_future.result(), seen)
else:
    collect(decode_image(img, requested_formats), seen)

results = []
for value in seen.values():
    if isinstance(value, list):
        results.extend(value)
    else:
        results.append(value)
print(json.dumps(results))
