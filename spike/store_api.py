#!/usr/bin/env python3
"""Store API lesend pruefen. Aufruf auf dem Mac mit /usr/bin/python3 (3.9)."""
import json
import os
import re
import sys
import urllib.request


def env(name):
    path = os.path.join(os.path.dirname(os.path.abspath(__file__)), ".env")
    values = {}
    if os.path.exists(path):
        with open(path) as handle:
            for line in handle:
                if "=" in line and not line.startswith("#"):
                    key, value = line.rstrip("\n").split("=", 1)
                    values[key.strip()] = value.strip()
    return values.get(name) or os.environ.get(name)


def extract_access_key(html):
    patterns = [
        r"\"accessKey\"\s*:\s*\"([^\"]+)\"",
        r"window\.accessKey\s*=\s*'([^']+)'",
    ]
    for pattern in patterns:
        match = re.search(pattern, html)
        if match:
            return match.group(1)
    return None


def main():
    base = (env("SHOP_BASE_URL") or "").rstrip("/")
    term = sys.argv[1] if len(sys.argv) > 1 else "Grill"
    if not base:
        sys.exit("SHOP_BASE_URL in spike/.env fehlt")
    html = urllib.request.urlopen(base + "/", timeout=30).read().decode()
    key = extract_access_key(html)
    if not key:
        sys.exit("accessKey nicht im Storefront-HTML gefunden")
    request = urllib.request.Request(
        base + "/store-api/search",
        data=json.dumps({"search": term, "limit": 5}).encode(),
        headers={"Content-Type": "application/json", "sw-access-key": key},
        method="POST",
    )
    with urllib.request.urlopen(request, timeout=30) as response:
        result = json.load(response)
    elements = [
        {
            "id": element["id"],
            "name": element["translated"]["name"],
            "number": element["productNumber"],
            "parentId": element.get("parentId"),
        }
        for element in result["elements"]
    ]
    print(json.dumps({
        "total": result["total"],
        "returned": len(elements),
        "aggregations": sorted(result.get("aggregations", {}).keys()),
        "elements": elements,
    }, ensure_ascii=False, indent=2))


if __name__ == "__main__":
    main()
