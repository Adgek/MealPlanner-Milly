#!/usr/bin/env python3
"""Check recipe files before the household uploads them.

    python3 scripts/check_recipe.py chicken-fajitas.json [more.json ...]

A file passes when the meal planner's upload would take it: it is valid against
the skill's copy of the schema (reference/recipe-file.schema.json), and it
clears the checks a JSON Schema can't express, which the upload also makes:

  - an amount has at most two decimal places;
  - the same ingredient in the same unit is not listed twice (case and spacing
    ignored);
  - the same bulk pack is not listed twice in "bulk_packs" (case and accents
    ignored; a marked row that "bulk_packs" also lists is one pack, and fine).

It adds the agent's own rules, which the upload doesn't make but the household
asked for:

  - "source" is filled in (an error);
  - "healthiness" is given (an error): the upload takes a file without it, but every
    dish the agent writes arrives rated;
  - an ingredient called by another name than the shared list's
    (reference/ingredient-names.md) is pointed out (a warning);
  - a cook given without the household asking, a bulk pack (a row marked
    "bulk_pack": true, or a name in "bulk_packs") that isn't one the household
    keeps (bulk-packs.md), and a "bulk_packs" name with no ingredient row of the
    same name (warnings);
  - no "cook_steps" is pointed out: one line as a reminder is enough (a warning).

Exit code 0: every file passes (warnings may be printed). 1: at least one file
would be refused. 2: a file could not be read. 3: the schema uses something this
checker doesn't understand, so it can't vouch for anything: update the skill.

Standard library only, no network. The meal planner's own test suite runs this
checker against the app's validator, so "passes here" means "uploads there".
"""

from __future__ import annotations

import json
import re
import sys
import unicodedata
from decimal import Decimal
from pathlib import Path

HERE = Path(__file__).resolve().parent
SCHEMA_PATH = HERE.parent / "reference" / "recipe-file.schema.json"
NAMES_PATH = HERE.parent / "reference" / "ingredient-names.md"
PACKS_PATH = HERE.parent / "bulk-packs.md"

# The upload's size limit (200 KB). One recipe is a few KB.
MAX_BYTES = 200 * 1024

# What the upload treats as space at the ends of a name (PHP's \s, Unicode's
# separators, and the zero-width characters).
INVISIBLE = "\\s\u00a0\u1680\u2000-\u200d\u2028\u2029\u202f\u205f\u2060\u3000\ufeff"

KNOWN_KEYWORDS = {
    "$schema", "title", "description", "$defs", "$ref",
    "type", "enum", "const",
    "properties", "required", "additionalProperties",
    "items", "minItems", "maxItems", "uniqueItems", "contains",
    "minLength", "maxLength", "pattern",
    "minimum", "maximum",
    "allOf", "not", "if", "then", "else",
}


class SchemaTooNew(Exception):
    pass


# --- JSON helpers -----------------------------------------------------------------


def reject_constant(name: str) -> None:
    raise ValueError(f"{name} is not a JSON number")


def load_json(text: str):
    return json.loads(text, parse_float=Decimal, parse_constant=reject_constant)


def json_type(value) -> str:
    if value is None:
        return "null"
    if isinstance(value, bool):
        return "boolean"
    if isinstance(value, (int, Decimal)):
        return "number"
    if isinstance(value, str):
        return "string"
    if isinstance(value, list):
        return "array"
    if isinstance(value, dict):
        return "object"
    return "unknown"


def is_integer(value) -> bool:
    if isinstance(value, bool):
        return False
    if isinstance(value, int):
        return True
    return isinstance(value, Decimal) and value == value.to_integral_value()


def json_equal(a, b) -> bool:
    if json_type(a) != json_type(b):
        return False
    if isinstance(a, list):
        return len(a) == len(b) and all(json_equal(x, y) for x, y in zip(a, b))
    if isinstance(a, dict):
        return a.keys() == b.keys() and all(json_equal(a[k], b[k]) for k in a)
    return a == b


def shown(value) -> str:
    if isinstance(value, Decimal):
        return str(value)
    return json.dumps(value, ensure_ascii=False, default=str)


# --- The schema, the subset of JSON Schema 2020-12 the recipe file uses -----------


class Validator:
    def __init__(self, schema: dict):
        self.root = schema
        self.check_keywords(schema, "#")

    def check_keywords(self, node, where: str) -> None:
        if isinstance(node, dict):
            for key, value in node.items():
                if key not in KNOWN_KEYWORDS:
                    raise SchemaTooNew(f'{where}: the schema uses "{key}", which this checker doesn\'t know')
                if key in ("properties", "$defs"):
                    for name, sub in value.items():
                        self.check_keywords(sub, f"{where}/{key}/{name}")
                elif key in ("items", "contains", "not", "if", "then", "else", "additionalProperties"):
                    self.check_keywords(value, f"{where}/{key}")
                elif key == "allOf":
                    for i, sub in enumerate(value):
                        self.check_keywords(sub, f"{where}/allOf/{i}")
                elif key == "$ref" and not str(value).startswith("#/"):
                    raise SchemaTooNew(f"{where}: a $ref outside the schema ({value})")
                elif key == "type":
                    for kind in value if isinstance(value, list) else [value]:
                        if kind not in ("null", "boolean", "number", "integer", "string", "array", "object"):
                            raise SchemaTooNew(f'{where}: an unknown type "{kind}"')

    def resolve(self, ref: str):
        node = self.root
        for part in ref[2:].split("/"):
            node = node[part]
        return node

    def errors(self, value, schema, path: str) -> list[str]:
        """Every way value breaks schema, as "path: problem" lines."""
        if schema is True:
            return []
        if schema is False:
            return [f"{path}: not allowed here."]
        found: list[str] = []
        add = found.append

        if "$ref" in schema:
            found += self.errors(value, self.resolve(schema["$ref"]), path)

        if "type" in schema:
            kinds = schema["type"] if isinstance(schema["type"], list) else [schema["type"]]
            actual = json_type(value)
            ok = actual in kinds or ("integer" in kinds and is_integer(value))
            if not ok:
                add(f"{path}: should be {' or '.join(kinds)}, not {shown(value)}.")
                return found

        if "const" in schema and not json_equal(value, schema["const"]):
            add(f"{path}: should be {shown(schema['const'])}, not {shown(value)}.")
        if "enum" in schema and not any(json_equal(value, option) for option in schema["enum"]):
            options = ", ".join(shown(option) for option in schema["enum"])
            add(f"{path}: {shown(value)} is not allowed. Use one of: {options}.")

        if isinstance(value, str):
            if "minLength" in schema and len(value) < schema["minLength"]:
                add(f"{path}: should not be empty.")
            if "maxLength" in schema and len(value) > schema["maxLength"]:
                add(f"{path}: keep it to {schema['maxLength']} characters or fewer.")
            if "pattern" in schema and re.search(schema["pattern"], value) is None:
                add(f"{path}: needs a visible character, on one line, with no tabs or control characters.")

        if json_type(value) == "number":
            if "minimum" in schema and value < schema["minimum"]:
                add(f"{path}: should be at least {schema['minimum']}.")
            if "maximum" in schema and value > schema["maximum"]:
                add(f"{path}: should be at most {schema['maximum']}.")

        if isinstance(value, list):
            if "minItems" in schema and len(value) < schema["minItems"]:
                add(f"{path}: needs at least {schema['minItems']}.")
            if "maxItems" in schema and len(value) > schema["maxItems"]:
                add(f"{path}: {len(value)} is more than {schema['maxItems']}.")
            if schema.get("uniqueItems"):
                for i, item in enumerate(value):
                    if any(json_equal(item, earlier) for earlier in value[:i]):
                        add(f"{path}[{i}]: {shown(item)} is listed twice.")
            if "items" in schema:
                for i, item in enumerate(value):
                    found += self.errors(item, schema["items"], f"{path}[{i}]")
            if "contains" in schema and not any(not self.errors(item, schema["contains"], path) for item in value):
                add(f"{path}: has none of what it needs.")

        if isinstance(value, dict):
            properties = schema.get("properties", {})
            for name in schema.get("required", []):
                if name not in value:
                    add(f"{join(path, name)}: missing.")
            for name, item in value.items():
                if name in properties:
                    found += self.errors(item, properties[name], join(path, name))
                elif "additionalProperties" in schema:
                    extra = schema["additionalProperties"]
                    if extra is False:
                        add(f"{join(path, name)}: not a field here. The fields are: {', '.join(properties)}.")
                    else:
                        found += self.errors(item, extra, join(path, name))

        for sub in schema.get("allOf", []):
            found += self.errors(value, sub, path)
        if "not" in schema and not self.errors(value, schema["not"], path):
            add(f"{path}: is something it must not be.")
        if "if" in schema:
            branch = "then" if not self.errors(value, schema["if"], path) else "else"
            if branch in schema:
                found += self.errors(value, schema[branch], path)

        return found


def join(path: str, name: str) -> str:
    return name if path == "" else f"{path}.{name}"


# --- What the upload checks beyond the schema ---------------------------------------


def tidy(text: str) -> str:
    return re.sub(f"^[{INVISIBLE}]+|[{INVISIBLE}]+$", "", text)


def ingredient_key(name: str, unit) -> str:
    collapse = lambda value: re.sub(r"\s+", " ", tidy(value if isinstance(value, str) else "")).lower()
    return collapse(name) + "|" + collapse(unit)


def pack_key(name: str) -> str:
    decomposed = unicodedata.normalize("NFD", name.strip())
    folded = "".join(ch for ch in decomposed if unicodedata.category(ch) != "Mn")
    return folded.lower().replace("ß", "ss")


def upload_checks(recipe: dict) -> list[str]:
    found: list[str] = []
    seen_rows: dict[str, int] = {}
    for i, row in enumerate(recipe.get("ingredients") or []):
        if not isinstance(row, dict):
            continue
        label = f"ingredients[{i}]" + (f" ({tidy(row['name'])})" if isinstance(row.get("name"), str) else "")
        amount = row.get("amount")
        if isinstance(amount, Decimal) and amount != amount.quantize(Decimal("0.01")):
            found.append(f"{label}.amount: has more than two decimal places. Round it first.")
        if isinstance(row.get("name"), str):
            key = ingredient_key(row["name"], row.get("unit"))
            if key in seen_rows:
                found.append(f"{label}: the same ingredient in the same unit as ingredients[{seen_rows[key]}]. Put the whole amount on one row.")
            else:
                seen_rows[key] = i
    seen_packs: dict[str, int] = {}
    for i, name in enumerate(recipe.get("bulk_packs") or []):
        if isinstance(name, str):
            key = pack_key(tidy(name))
            if key in seen_packs:
                found.append(f'bulk_packs[{i}]: "{tidy(name)}" is the same pack as bulk_packs[{seen_packs[key]}].')
            else:
                seen_packs[key] = i
    return found


# --- The agent's own rules ----------------------------------------------------------


def shared_names() -> dict[str, str]:
    """Other names (lowercased) -> the shared name, from reference/ingredient-names.md."""
    aliases: dict[str, str] = {}
    if not NAMES_PATH.exists():
        return aliases
    for line in NAMES_PATH.read_text(encoding="utf-8").splitlines():
        cells = [cell.strip() for cell in line.strip().strip("|").split("|")]
        if not line.startswith("|") or len(cells) != 4 or cells[0] in ("Name", "") or cells[0].startswith("-"):
            continue
        for alias in filter(None, (a.strip() for a in cells[3].split(","))):
            aliases[alias.lower()] = cells[0]
    return aliases


def household_packs() -> set[str] | None:
    """The packs the household keeps (pack keys), from bulk-packs.md, or None without the file."""
    if not PACKS_PATH.exists():
        return None
    return {
        pack_key(tidy(line[2:]))
        for line in PACKS_PATH.read_text(encoding="utf-8").splitlines()
        if line.startswith("- ") and tidy(line[2:])
    }


def agent_rules(recipe: dict) -> tuple[list[str], list[str]]:
    errors: list[str] = []
    warnings: list[str] = []
    if not isinstance(recipe.get("source"), str) or tidy(recipe["source"]) == "":
        errors.append('source: always fill it in: the page URL, "YouTube: <url>", or "Pasted recipe: <where it is from>".')
    if recipe.get("healthiness") is None:
        errors.append('healthiness: always rate the dish: "healthy", "medium" or "unhealthy". When unsure, "medium".')
    waiting = recipe.get("waiting_on_household") or []
    if recipe.get("cookable_by") is not None and "cookable_by" not in waiting:
        warnings.append("cookable_by: set without asking the household. Fine only if they told you who cooks it.")
    aliases = shared_names()
    rows = [row for row in recipe.get("ingredients") or [] if isinstance(row, dict) and isinstance(row.get("name"), str)]
    for i, row in enumerate(rows):
        better = aliases.get(tidy(row["name"]).lower())
        if better:
            warnings.append(f'ingredients[{i}].name: "{row["name"]}" is "{better}" on the shared list. Use that, so the grocery list adds them up.')
    names = {pack_key(tidy(row["name"])) for row in rows}
    kept = household_packs()
    not_kept = "is not one of the household's packs (bulk-packs.md), so the upload would start a new one. Leave it unmarked unless they told you they keep it."
    for i, row in enumerate(rows):
        if row.get("bulk_pack") is True and kept is not None and pack_key(tidy(row["name"])) not in kept:
            warnings.append(f'ingredients[{i}].bulk_pack: "{row["name"]}" {not_kept}')
    for i, pack in enumerate(recipe.get("bulk_packs") or []):
        if not isinstance(pack, str):
            continue
        if kept is not None and pack_key(tidy(pack)) not in kept:
            warnings.append(f'bulk_packs[{i}]: "{pack}" {not_kept}')
        if pack_key(tidy(pack)) not in names:
            warnings.append(f'bulk_packs[{i}]: "{pack}" has no ingredient row of the same name.')
    if not recipe.get("cook_steps"):
        warnings.append("cook_steps: none. Write the steps, or one line as a reminder when the source has no method.")
    return errors, warnings


def hint(line: str) -> str:
    """Say what to do about a missing cook or effort tier, and not to use null for a rating."""
    for field in ("cookable_by", "effort_tier"):
        if line.startswith(field + ":") and ("missing" in line or "should be string" in line):
            return f"{field}: needs a value, or list \"{field}\" in waiting_on_household for the household to answer."
    if line.startswith("healthiness:"):
        # The schema takes null, for a recipe nobody has rated. The agent always rates.
        return line.replace(", null.", ".")
    return line


def summary(recipe: dict) -> str:
    rows = recipe.get("ingredients") or []
    guessed = [row["name"] for row in rows if isinstance(row, dict) and row.get("amount_guessed") is True]
    waiting = recipe.get("waiting_on_household") or []
    parts = [f"{len(rows)} ingredients"]
    steps = recipe.get("cook_steps") or []
    if steps:
        parts.append("a reminder of how to cook it" if len(steps) == 1 else f"{len(steps)} cooking steps")
    if recipe.get("effort_tier"):
        parts.append(str(recipe["effort_tier"]))
    parts.append(f"rated {recipe.get('healthiness')}")
    if waiting:
        parts.append("left to the household: " + ", ".join(waiting))
    if guessed:
        parts.append("guessed: " + ", ".join(guessed))
    return f"{recipe.get('name')} ({'; '.join(parts)})"


# --- Running it -----------------------------------------------------------------------


def check(path: Path, validator: Validator) -> int:
    try:
        raw = path.read_bytes()
    except OSError as failure:
        print(f"UNREADABLE {path}: {failure}")
        return 2
    if len(raw) > MAX_BYTES:
        print(f"REFUSED {path}\n  the file is over {MAX_BYTES // 1024} KB: is it the right file?")
        return 1
    try:
        recipe = load_json(raw.decode("utf-8").removeprefix("\ufeff"))
    except ValueError as failure:
        print(f"REFUSED {path}\n  not JSON ({failure}). A recipe file is one JSON object.")
        return 1
    if not isinstance(recipe, dict):
        print(f"REFUSED {path}\n  JSON, but not one object starting with {{.")
        return 1

    problems = [hint(line) for line in validator.errors(recipe, validator.root, "")]
    problems += upload_checks(recipe)
    rule_errors, warnings = agent_rules(recipe)
    problems += rule_errors

    if problems:
        print(f"REFUSED {path}: {len(problems)} problem{'s' if len(problems) != 1 else ''}")
        for line in dict.fromkeys(problems):
            print(f"  {line}")
    else:
        print(f"OK {path}: {summary(recipe)}")
    for line in warnings:
        print(f"  warning: {line}")
    return 1 if problems else 0


def main() -> None:
    if len(sys.argv) < 2:
        print("Usage: python3 check_recipe.py <recipe.json> [more.json ...]", file=sys.stderr)
        sys.exit(2)
    try:
        validator = Validator(load_json(SCHEMA_PATH.read_text(encoding="utf-8")))
    except SchemaTooNew as failure:
        print(f"The checker is older than its schema: {failure}. Update the recipe agent skill.", file=sys.stderr)
        sys.exit(3)
    worst = 0
    for name in sys.argv[1:]:
        worst = max(worst, check(Path(name), validator))
    sys.exit(worst)


if __name__ == "__main__":
    main()
