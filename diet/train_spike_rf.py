"""
Offline Random Forest Regressor Trainer & Native PHP Compiler
for DiaWell's Pre-Meal Spike Simulator & Walk-to-Balance Engine.

Delegates to `ai_service/train_rf.py` so both entrypoints train and export
the exact same high-accuracy Random Forest ensemble (`PreMealSpikePredictor.php`
and `ai_service/pre_meal_rf_model.json`).
"""

import sys
from pathlib import Path

AI_SERVICE_DIR = Path(__file__).resolve().parent.parent / "ai_service"
if str(AI_SERVICE_DIR) not in sys.path:
    sys.path.insert(0, str(AI_SERVICE_DIR))

from train_rf import train_and_export  # noqa: E402


if __name__ == "__main__":
    train_and_export()
