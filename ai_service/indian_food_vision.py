"""
Shared High-Precision Indian Food Vision Pipeline (Qwen2.5-VL 3B).
Uses 672px (28x24) native patch alignment, subtle sharpness/contrast boost,
and structured per-item decomposition for accurate macro totals.
"""

import base64
import io
import json
import re
from typing import Any

import ollama
from fastapi import HTTPException
from PIL import Image, ImageEnhance, ImageOps


def preprocess_food_image(image_bytes: bytes) -> str:
    with Image.open(io.BytesIO(image_bytes)) as img:
        transposed = ImageOps.exif_transpose(img)
        rgb_img = transposed.convert("RGB")
        rgb_img = ImageEnhance.Sharpness(rgb_img).enhance(1.15)
        rgb_img = ImageEnhance.Contrast(rgb_img).enhance(1.05)
        rgb_img.thumbnail((672, 672), Image.Resampling.LANCZOS)
        buf = io.BytesIO()
        rgb_img.save(buf, format="JPEG", quality=85)
        return base64.b64encode(buf.getvalue()).decode("utf-8")


async def analyze_indian_food_image(image_bytes: bytes) -> dict[str, Any]:
    img_b64 = preprocess_food_image(image_bytes)

    prompt = (
        "Analyze this food photo for a diabetic patient. "
        "First check if it clearly shows edible human food or a beverage. "
        "If it shows a person/selfie, body part, animal, object, screen, document, empty plate, "
        "or non-food, set is_food to false, food_items to 'Not Found', and items_breakdown to []. "
        "Otherwise decompose every visible item into items_breakdown. "
        "Return ONLY strict JSON (no markdown) with keys: "
        "is_food (bool), visual_clues (string), "
        "items_breakdown (list of {name, portion, calories, carbs_g, fiber_g, protein_g, fat_g, gi_tier (1|2|3)}), "
        "food_items (combined dish name), desi_plate_swap (under 14 words)."
    )

    client = ollama.AsyncClient(host="http://127.0.0.1:11434")
    resp = await client.chat(
        model="qwen2.5vl:3b",
        messages=[{"role": "user", "content": prompt, "images": [img_b64]}],
        format="json",
        keep_alive="30m",
        options={"num_ctx": 3072, "num_predict": 320, "temperature": 0.05},
    )

    raw = resp["message"]["content"].strip()
    if raw.startswith("```"):
        raw = re.sub(r"^```(?:json)?\s*", "", raw)
        raw = re.sub(r"\s*```$", "", raw)
    match = re.search(r"\{.*\}", raw, re.DOTALL)
    parsed = json.loads(match.group(0) if match else raw)

    is_food_raw = parsed.get("is_food", False)
    is_food = is_food_raw is True or str(is_food_raw).strip().lower() == "true"
    food_items = str(parsed.get("food_items", "")).strip()
    invalid_names = {"", "not found", "unspecified", "unknown", "none", "no food", "n/a"}

    breakdown = parsed.get("items_breakdown") or []
    if isinstance(breakdown, list) and len(breakdown) > 0:
        calories = sum(float(it.get("calories", 0) or 0) for it in breakdown)
        carbs = sum(float(it.get("carbs_g", 0) or 0) for it in breakdown)
        fiber = sum(float(it.get("fiber_g", 0) or 0) for it in breakdown)
        protein = sum(float(it.get("protein_g", 0) or 0) for it in breakdown)
        fat = sum(float(it.get("fat_g", 0) or 0) for it in breakdown)
        gi_tier = max(int(it.get("gi_tier", 2) or 2) for it in breakdown)
    else:
        calories = float(parsed.get("calories", 0) or 0)
        carbs = float(parsed.get("carbs_g", 0) or 0)
        fiber = float(parsed.get("fiber_g", 0) or 0)
        protein = float(parsed.get("protein_g", 0) or 0)
        fat = float(parsed.get("fat_g", 0) or 0)
        gi_tier = int(parsed.get("gi_tier", 2) or 2)

    if (
        not is_food
        or food_items.lower() in invalid_names
        or (carbs <= 0.0 and protein <= 0.0 and fat <= 0.0 and calories <= 0.0)
    ):
        raise HTTPException(
            status_code=422,
            detail="Food Not Found (Unspecified Item). Please capture or upload a clear photo of a meal or drink.",
        )

    net_carbs = round(max(0.0, carbs - fiber), 1)
    return {
        "is_food": True,
        "visual_clues": str(parsed.get("visual_clues", "")),
        "items_breakdown": breakdown,
        "food_items": food_items,
        "calories": round(calories, 1),
        "carbs_g": round(carbs, 1),
        "fiber_g": round(fiber, 1),
        "net_carbs_g": net_carbs,
        "protein_g": round(protein, 1),
        "fat_g": round(fat, 1),
        "gi_tier": max(1, min(3, gi_tier)),
        "desi_plate_swap": str(
            parsed.get("desi_plate_swap", "Reduce refined carbs and pair with curd or keerai.")
        ),
    }
