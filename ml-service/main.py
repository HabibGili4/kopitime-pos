from contextlib import asynccontextmanager
from pathlib import Path
from typing import Literal, Optional
import logging
import math
import os
import secrets

import joblib
import pandas as pd
from fastapi import Depends, FastAPI, Header, HTTPException, status
from pydantic import BaseModel, ConfigDict, Field, field_validator

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s | %(levelname)s | %(name)s | %(message)s",
)
logger = logging.getLogger("kopitime-ml-service")

BASE_DIR = Path(__file__).resolve().parent
MODEL_PATH = BASE_DIR / "models" / "kopitime_prep_model.joblib"
FEATURE_COLUMNS = ["traffic_level", "time_of_day", "weather", "order_channel"]
STUB_PREP_TIME_MIN = 10.0

INTERNAL_API_TOKEN = os.getenv("ML_INTERNAL_TOKEN", "")
IS_PROD = os.getenv("APP_ENV", "local") == "production"


@asynccontextmanager
async def lifespan(app: FastAPI):
    app.state.model = None
    app.state.model_loaded = False

    if MODEL_PATH.exists() and MODEL_PATH.is_file():
        try:
            app.state.model = joblib.load(MODEL_PATH)
            app.state.model_loaded = True
            logger.info("Model berhasil dimuat dari: %s", MODEL_PATH)
        except Exception:
            logger.exception("Gagal memuat model di %s. Beralih ke mode stub_v0.", MODEL_PATH)
            app.state.model = None
            app.state.model_loaded = False
    else:
        logger.warning("File model tidak ditemukan di %s. Berjalan dalam mode stub_v0.", MODEL_PATH)

    yield

    app.state.model = None
    app.state.model_loaded = False


app = FastAPI(
    title="KopiTime POS - Prep Time Prediction Service",
    version="1.0.0",
    lifespan=lifespan,
    docs_url=None if IS_PROD else "/docs",
    redoc_url=None if IS_PROD else "/redoc",
)


def verify_internal_token(x_internal_token: Optional[str] = Header(default=None)) -> None:
    if not INTERNAL_API_TOKEN:
        return
    if not x_internal_token or not secrets.compare_digest(x_internal_token, INTERNAL_API_TOKEN):
        raise HTTPException(
            status_code=status.HTTP_401_UNAUTHORIZED,
            detail="Invalid or missing internal service token",
        )


TrafficLevel = Literal["Low", "Medium", "High"]
TimeOfDay = Literal["Morning", "Afternoon", "Evening", "Night"]
WeatherType = Literal["Clear", "Rainy"]
OrderChannel = Literal["dine_in", "takeaway", "group_ojol"]


class PrepTimeRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    traffic_level: Optional[TrafficLevel] = Field(default="Low", examples=["High"])
    time_of_day: Optional[TimeOfDay] = Field(default="Morning", examples=["Morning"])
    weather: Optional[WeatherType] = Field(default="Clear", examples=["Rainy"])
    order_channel: Optional[OrderChannel] = Field(default="dine_in", examples=["group_ojol"])

    @field_validator("traffic_level", "time_of_day", "weather", "order_channel", mode="before")
    @classmethod
    def strip_whitespace(cls, value: object) -> object:
        return value.strip() if isinstance(value, str) else value


class PrepTimeResponse(BaseModel):
    model_config = ConfigDict(extra="forbid")

    base_prep_time_min: float = Field(ge=1.0, le=180.0)
    model_version: Literal["stub_v0", "ml_v1"]

    @field_validator("base_prep_time_min", mode="before")
    @classmethod
    def sanitize_prediction(cls, value: float) -> float:
        num = float(value)
        if not math.isfinite(num):
            raise ValueError("Prediction result is not a finite number")
        return round(min(180.0, max(1.0, num)), 1)


class HealthResponse(BaseModel):
    model_config = ConfigDict(extra="forbid")

    status: Literal["ok"]
    model_loaded: bool


@app.get("/health", response_model=HealthResponse)
def health_check() -> HealthResponse:
    return HealthResponse(
        status="ok",
        model_loaded=bool(app.state.model_loaded),
    )


@app.post(
    "/predict-prep-time",
    response_model=PrepTimeResponse,
    dependencies=[Depends(verify_internal_token)],
)
def predict_prep_time(payload: PrepTimeRequest) -> PrepTimeResponse:
    if not app.state.model_loaded or app.state.model is None:
        return PrepTimeResponse(
            base_prep_time_min=STUB_PREP_TIME_MIN,
            model_version="stub_v0",
        )

    input_df = pd.DataFrame([payload.model_dump()], columns=FEATURE_COLUMNS)

    try:
        raw_prediction = app.state.model.predict(input_df)[0]
        return PrepTimeResponse(
            base_prep_time_min=raw_prediction,
            model_version="ml_v1",
        )
    except Exception:
        logger.exception("Error saat inferensi model. Fallback ke stub_v0.")
        return PrepTimeResponse(
            base_prep_time_min=STUB_PREP_TIME_MIN,
            model_version="stub_v0",
        )
