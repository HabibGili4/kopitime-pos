from contextlib import asynccontextmanager
from pathlib import Path
from typing import Literal, Optional
import logging

import joblib
import pandas as pd
from fastapi import FastAPI
from pydantic import BaseModel, Field

logging.basicConfig(level=logging.INFO)
logger = logging.getLogger("kopitime-ml-service")

BASE_DIR = Path(__file__).resolve().parent
MODEL_PATH = BASE_DIR / "models" / "kopitime_prep_model.joblib"
FEATURE_COLUMNS = ["traffic_level", "time_of_day", "weather", "order_channel"]
STUB_PREP_TIME_MIN = 10.0


@asynccontextmanager
async def lifespan(app: FastAPI):
    app.state.model = None
    app.state.model_loaded = False

    if MODEL_PATH.exists() and MODEL_PATH.is_file():
        try:
            app.state.model = joblib.load(MODEL_PATH)
            app.state.model_loaded = True
            logger.info(f"Model berhasil dimuat dari: {MODEL_PATH}")
        except Exception as exc:
            logger.error(f"Gagal memuat model di {MODEL_PATH} ({exc}). Beralih ke mode stub_v0.")
            app.state.model = None
            app.state.model_loaded = False
    else:
        logger.warning(f"File model tidak ditemukan di {MODEL_PATH}. Berjalan dalam mode stub_v0.")

    yield

    app.state.model = None
    app.state.model_loaded = False


app = FastAPI(
    title="KopiTime POS - Prep Time Prediction Service",
    version="1.0.0",
    lifespan=lifespan,
)


class PrepTimeRequest(BaseModel):
    traffic_level: Optional[str] = Field(default="Low", examples=["High"])
    time_of_day: Optional[str] = Field(default="Morning", examples=["Morning"])
    weather: Optional[str] = Field(default="Clear", examples=["Rainy"])
    order_channel: Optional[str] = Field(default="dine_in", examples=["group_ojol"])


class PrepTimeResponse(BaseModel):
    base_prep_time_min: float
    model_version: Literal["stub_v0", "ml_v1"]


class HealthResponse(BaseModel):
    status: Literal["ok"]
    model_loaded: bool


@app.get("/health", response_model=HealthResponse)
def health_check() -> HealthResponse:
    return HealthResponse(
        status="ok",
        model_loaded=bool(app.state.model_loaded),
    )


@app.post("/predict-prep-time", response_model=PrepTimeResponse)
def predict_prep_time(payload: PrepTimeRequest) -> PrepTimeResponse:
    if not app.state.model_loaded or app.state.model is None:
        return PrepTimeResponse(
            base_prep_time_min=STUB_PREP_TIME_MIN,
            model_version="stub_v0",
        )

    row = {
        "traffic_level": payload.traffic_level,
        "time_of_day": payload.time_of_day,
        "weather": payload.weather,
        "order_channel": payload.order_channel,
    }
    input_df = pd.DataFrame([row], columns=FEATURE_COLUMNS)

    try:
        prediction = app.state.model.predict(input_df)[0]
        base_minutes = round(max(1.0, float(prediction)), 1)
        return PrepTimeResponse(
            base_prep_time_min=base_minutes,
            model_version="ml_v1",
        )
    except Exception as exc:
        logger.error(f"Error saat inferensi model ({exc}). Fallback ke stub_v0.")
        return PrepTimeResponse(
            base_prep_time_min=STUB_PREP_TIME_MIN,
            model_version="stub_v0",
        )
