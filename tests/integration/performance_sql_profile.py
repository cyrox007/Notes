"""Общий адаптер HTTP-проверок к SQL-профилю Notes 1.3."""

import json
import os
from pathlib import Path
import subprocess


def general_counts(started_at):
    """Единый источник нормализованной статистики ядра Notes 1.3."""
    root = Path(__file__).resolve().parents[2]
    result = subprocess.run(
        ["php", str(root / "tools/performance/sample-metrics.php"),
         "--sql-general-counts", "--since=" + started_at],
        cwd=root, env={**os.environ, "PERF_FIXTURE_CONFIRM": "WORKSPACE_PERFORMANCE_ONLY",
                       "PERF_ISOLATED_STAND": "1", "PERF_SQL_LOG_DISPOSABLE": "1"},
        check=True, capture_output=True, text=True, timeout=30,
    )
    report = json.loads(result.stdout)
    if not report["valid"]:
        raise RuntimeError("Общий SQL-профиль недостоверен")
    return report["digests"]
