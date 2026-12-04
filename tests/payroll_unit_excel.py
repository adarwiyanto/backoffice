"""Run with python payroll_unit_excel.py "Gaji Nov 2026.xlsx". Requires openpyxl and PHP CLI.
Compares unit budgets and pools to saved workbook calculations, using aggregate payroll inputs.
The workbook and employee identifiers are never written to the patch.
"""
from pathlib import Path
import json
import subprocess
import sys
from decimal import Decimal, ROUND_HALF_UP
from openpyxl import load_workbook

book = load_workbook(sys.argv[1], data_only=True, read_only=True)
engine = Path(__file__).resolve().parents[1] / "core" / "UnitPayrollEngine.php"
php = ("require $argv[1]; $args=json_decode(stream_get_contents(STDIN),true,512,"
       "JSON_THROW_ON_ERROR); echo json_encode(pu_calculate(...$args)['totals']);")

def val(sheet, cell):
    n = book[sheet][cell].value
    if not isinstance(n, (int, float)):
        raise ValueError(f"Cached numeric value missing at {sheet}!{cell}")
    return n

def rupiah(x):
    return int(Decimal(str(x)).quantize(Decimal("1"), rounding=ROUND_HALF_UP))

def test(unit, gross, base, overtime, cfg, expected, **extra):
    aggregate = {"name": "Agregat uji", "base": base, "overtime": overtime, "points": 1}
    source = {"unit": unit, "gross": gross, "people": {"test": aggregate}, **extra}
    config = {"casual": 0, "deduction": 0, "ded_belitung": 0, "ded_bangka": 0, **cfg}
    run = subprocess.run(["php", "-r", php, str(engine)], input=json.dumps([source, config]),
                         text=True, capture_output=True, check=True)
    result = json.loads(run.stdout)
    for key, cached in expected.items():
        if result[key] != rupiah(cached):
            raise AssertionError(f"{unit}/{key}: {result[key]} vs {rupiah(cached)}")
    print("PASS", unit, {key: result[key] for key in expected})

basis = val("toko", "E2")
test("belitung", basis, val("toko", "D4"), val("toko", "D5"),
     {"rate": val("toko", "C3")*100, "admin": val("toko", "C7")*100},
     {"budget": val("toko", "D3"), "pool": val("toko", "D6"), "admin": val("toko", "D7")},
     days=[{"date": "agregat", "regular": basis, "products": {}}], rules={},
     status={"test": {"agregat": "hadir"}})
pgk = val("rincian bangka", "F2")
test("bangka", pgk, val("rincian bangka", "E4"), 0,
     {"rate": val("rincian bangka", "D3")*100, "admin": val("rincian bangka", "D6")*100},
     {"budget": val("rincian bangka", "E3"), "pool": val("rincian bangka", "E5"),
      "admin": val("rincian bangka", "E6")})
test("dapur", val("dapur", "E2"), val("dapur", "D6"), val("dapur", "D7"),
     {"rate": round(val("dapur", "C3")*100,2), "admin": val("dapur", "C9")*100,
      "casual": val("dapur", "D4")},
     {"budget": val("dapur", "D3"), "pool": val("dapur", "D8"), "admin": val("dapur", "D9")})
test("bo", basis + pgk, val("admin", "D6"), val("admin", "D7"),
     {"belitung": val("admin", "C4")*100, "bangka": val("admin", "C5")*100},
     {"budget": val("admin", "D4") + val("admin", "D5"), "pool": val("admin", "D8")},
     branches={"belitung": basis, "bangka": pgk})

