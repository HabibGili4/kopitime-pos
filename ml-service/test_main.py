import joblib
import numpy as np
import pandas as pd
import pytest
from fastapi.testclient import TestClient

import main
from main import app


class DummyModel:
    """Model tiruan untuk menguji alur ml_v1 dan verifikasi kontrak DataFrame."""

    def __init__(self, fixed_output: float = 14.56):
        self.fixed_output = fixed_output
        self.last_df: pd.DataFrame | None = None

    def predict(self, df: pd.DataFrame) -> np.ndarray:
        self.last_df = df.copy()
        return np.array([self.fixed_output])


class BrokenModel:
    """Model tiruan untuk menguji fallback jika terjadi error saat inferensi."""

    def predict(self, df: pd.DataFrame) -> np.ndarray:
        raise RuntimeError("Simulasi error internal scikit-learn")


@pytest.fixture
def client_stub_mode(monkeypatch, tmp_path):
    """Simulasi server menyala saat file kopitime_prep_model.joblib BELUM ada."""
    missing_model_path = tmp_path / "tidak_ada.joblib"
    monkeypatch.setattr(main, "MODEL_PATH", missing_model_path)

    with TestClient(app) as client:
        yield client


@pytest.fixture
def client_ml_mode(monkeypatch, tmp_path):
    """Simulasi server menyala saat file kopitime_prep_model.joblib SUDAH ada."""
    model_file = tmp_path / "kopitime_prep_model.joblib"
    dummy = DummyModel(fixed_output=14.56)
    joblib.dump(dummy, model_file)

    monkeypatch.setattr(main, "MODEL_PATH", model_file)

    with TestClient(app) as client:
        yield client, dummy


# ==============================================================================
# 1. ACCEPTANCE CRITERIA ISS-002A (STUB MODE & ML MODE)
# ==============================================================================

def test_health_and_predict_in_stub_mode(client_stub_mode):
    health_res = client_stub_mode.get("/health")
    assert health_res.status_code == 200
    assert health_res.json() == {"status": "ok", "model_loaded": False}

    pred_res = client_stub_mode.post(
        "/predict-prep-time",
        json={
            "traffic_level": "High",
            "time_of_day": "Morning",
            "weather": "Rainy",
            "order_channel": "group_ojol",
        },
    )
    assert pred_res.status_code == 200
    assert pred_res.json() == {
        "base_prep_time_min": 10.0,
        "model_version": "stub_v0",
    }


def test_health_and_predict_in_ml_mode_and_dataframe_contract(client_ml_mode):
    client, _ = client_ml_mode

    health_res = client.get("/health")
    assert health_res.status_code == 200
    assert health_res.json() == {"status": "ok", "model_loaded": True}

    spy_model = DummyModel(fixed_output=14.56)
    app.state.model = spy_model

    payload = {
        "traffic_level": "High",
        "time_of_day": "Morning",
        "weather": "Rainy",
        "order_channel": "group_ojol",
    }
    pred_res = client.post("/predict-prep-time", json=payload)

    assert pred_res.status_code == 200
    assert pred_res.json() == {
        "base_prep_time_min": 14.6,
        "model_version": "ml_v1",
    }

    assert spy_model.last_df is not None
    assert list(spy_model.last_df.columns) == [
        "traffic_level",
        "time_of_day",
        "weather",
        "order_channel",
    ]
    assert spy_model.last_df.iloc[0].to_dict() == payload


def test_graceful_fallback_when_model_inference_crashes(client_ml_mode):
    client, _ = client_ml_mode
    app.state.model = BrokenModel()

    pred_res = client.post("/predict-prep-time", json={"weather": "Clear"})
    assert pred_res.status_code == 200
    assert pred_res.json() == {
        "base_prep_time_min": 10.0,
        "model_version": "stub_v0",
    }


# ==============================================================================
# 2. EDGE BOUNDARY & VALIDATION TESTS
# ==============================================================================

def test_null_partial_and_whitespace_sanitization(client_ml_mode):
    client, _ = client_ml_mode
    spy_model = DummyModel(fixed_output=9.2)
    app.state.model = spy_model

    pred_res = client.post(
        "/predict-prep-time",
        json={"traffic_level": None, "weather": "  Clear  "},
    )
    assert pred_res.status_code == 200
    assert pred_res.json()["model_version"] == "ml_v1"

    row = spy_model.last_df.iloc[0].to_dict()
    assert pd.isna(row["traffic_level"])
    assert row["time_of_day"] == "Morning"
    assert row["weather"] == "Clear"
    assert row["order_channel"] == "dine_in"


@pytest.mark.parametrize(
    "invalid_payload",
    [
        {"unknown_field": "hacker"},
        {"weather": "Stormy"},
        {"order_channel": "gojek"},
        {"traffic_level": "high"},
        {"time_of_day": 123},
        {"weather": "A" * 10000},
    ],
)
def test_rejects_invalid_or_malicious_payload_with_422(client_stub_mode, invalid_payload):
    res = client_stub_mode.post("/predict-prep-time", json=invalid_payload)
    assert res.status_code == 422


def test_output_clamping_and_non_finite_fallback(client_ml_mode):
    client, _ = client_ml_mode

    app.state.model = DummyModel(fixed_output=-5.4)
    res_min = client.post("/predict-prep-time", json={})
    assert res_min.status_code == 200
    assert res_min.json()["base_prep_time_min"] == 1.0

    app.state.model = DummyModel(fixed_output=999.9)
    res_max = client.post("/predict-prep-time", json={})
    assert res_max.status_code == 200
    assert res_max.json()["base_prep_time_min"] == 180.0

    for bad_value in [float("nan"), float("inf"), float("-inf")]:
        app.state.model = DummyModel(fixed_output=bad_value)
        res_bad = client.post("/predict-prep-time", json={})
        assert res_bad.status_code == 200
        assert res_bad.json() == {
            "base_prep_time_min": 10.0,
            "model_version": "stub_v0",
        }
