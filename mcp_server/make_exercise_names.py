#!/usr/bin/env python3
"""Garmin's exercise names, from the FIT profile, as connectstats_mcp/exercise_names.json.

    python3 mcp_server/make_exercise_names.py <FitFileParser>/python/Profile.xlsx

A `set` message gives an exercise as a category and a number, whose names are in one type per
category, `<category>_exercise_name`. Run it again with the profile of a new `fitjson` version.
Standard library only.
"""

import json
import re
import sys
import zipfile
import xml.etree.ElementTree as ET
from pathlib import Path

NS = "{http://schemas.openxmlformats.org/spreadsheetml/2006/main}"
OUT = Path(__file__).parent / "connectstats_mcp" / "exercise_names.json"
SUFFIX = "_exercise_name"


def rows(book: zipfile.ZipFile, sheet: str):
    """The rows of a sheet, as {column letter: text}."""
    texts = ["".join(t.text or "" for t in item.iter(f"{NS}t")) for item in ET.fromstring(book.read("xl/sharedStrings.xml"))]
    for row in ET.fromstring(book.read(sheet)).iter(f"{NS}row"):
        out = {}
        for cell in row:
            value = cell.find(f"{NS}v")
            if value is not None:
                out[re.match("[A-Z]+", cell.get("r"))[0]] = texts[int(value.text)] if cell.get("t") == "s" else value.text
        yield out


def main(profile: str) -> None:
    names: dict[str, dict[str, str]] = {}
    current = None
    with zipfile.ZipFile(profile) as book:
        for row in rows(book, "xl/worksheets/sheet1.xml"):  # Types: type, base type, value name, value
            if row.get("A"):
                current = row["A"].removesuffix(SUFFIX) if row["A"].endswith(SUFFIX) else None
            elif current and row.get("C"):
                names.setdefault(current, {})[str(int(row["D"], 0))] = row["C"]
    if "squat" not in names:
        sys.exit("no exercise names: is this the FIT SDK's Profile.xlsx?")
    lines = [f'"{category}": {json.dumps(table)}' for category, table in names.items()]
    OUT.write_text("{\n" + ",\n".join(lines) + "\n}\n")
    print(f"{OUT}: {len(names)} categories, {sum(map(len, names.values()))} names")


if __name__ == "__main__":
    main(*sys.argv[1:2] or sys.exit(__doc__))
