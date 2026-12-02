
import csv
from collections import defaultdict
from decimal import Decimal, InvalidOperation
from pathlib import Path

from openpyxl import load_workbook
from openpyxl.utils import column_index_from_string, get_column_letter

workbook_path = Path("RMB main.xlsx")
csv_path = (
    Path.home()
    / "Downloads/flowtracker_supplier_price_migration_kit/data/price_tiers.csv"
)

starts = [50, 100, 200, 300, 500, 1000, 2000, 5000]
groups = defaultdict(list)

with csv_path.open(newline="", encoding="utf-8-sig") as f:
    for row in csv.DictReader(f):
        key = (
            row["source_sheet"],
            int(row["source_row"]),
            row["product_reference_code"],
            row["supplier_short_code"],
            row["supplier_slot"],
        )
        groups[key].append(row)

by_sheet = defaultdict(lambda: defaultdict(list))
max_column = 0

for key, source_rows in groups.items():
    offsets = set()

    for row in source_rows:
        q = int(row["quantity_min"])

        if q in starts:
            offsets.add(
                column_index_from_string(row["source_column"])
                - starts.index(q)
            )

    if len(offsets) != 1:
        continue

    base = offsets.pop()

    by_sheet[key[0]][key[1]].append((key, source_rows, base))
    max_column = max(max_column, base + 9)

def numeric_price(value):
    if value is None or isinstance(value, bool) or value == "":
        return ""

    try:
        number = Decimal(str(value))
    except (InvalidOperation, ValueError):
        return ""

    if not number.is_finite() or number < 0:
        return ""

    return format(number, "f")

output = []

wb = load_workbook(
    workbook_path,
    read_only=True,
    data_only=True
)

for sheet_name, wanted_rows in by_sheet.items():
    ws = wb[sheet_name]
    ws.reset_dimensions()
    last_row = max(wanted_rows)

    for row_number, values in enumerate(
        ws.iter_rows(max_col=max_column, values_only=True),
        start=1
    ):
        if row_number in wanted_rows:
            for key, source_rows, base in wanted_rows[row_number]:
                _, _, ref, supplier, slot = key

                existing = {
                    int(r["quantity_min"]): numeric_price(r["unit_price"])
                    for r in source_rows
                }

                for quantity, offset in [(10000, 8), (20000, 9)]:
                    index = base + offset - 1
                    value = numeric_price(values[index])

                    if value == "":
                        continue

                    if quantity in existing:
                        if Decimal(existing[quantity]) == Decimal(value):
                            continue
                        status = "CONFLICT - review existing tier"
                    else:
                        status = "MISSING - review before import"

                    output.append([
                        ref,
                        source_rows[0]["product_name"],
                        supplier,
                        slot,
                        row_number,
                        quantity,
                        value,
                        get_column_letter(base + offset),
                        len(existing),
                        status
                    ])

        if row_number >= last_row:
            break

    print("Audited sheet:", sheet_name)

wb.close()

out = Path("missing_upper_price_tiers_audit.csv")

with out.open("w", newline="", encoding="utf-8-sig") as f:
    writer = csv.writer(f)
    writer.writerow([
        "Product Reference",
        "Product Name",
        "Supplier Code",
        "Supplier Slot",
        "Excel Row",
        "Quantity From",
        "CNY Unit Price",
        "Excel Column",
        "Existing CSV Tier Count",
        "Status",
    ])
    writer.writerows(output)

print("Audit rows:", len(output))
print("Report:", out.resolve())
PY
