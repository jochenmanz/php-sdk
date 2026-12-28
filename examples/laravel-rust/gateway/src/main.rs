//! Reads temperatures from sensors and reports them to the `Sensor` actors, which a Laravel app hosts.
//!
//! This app knows only the type and the ID of an actor. Dapr finds the app that hosts it.

use std::error::Error;

use chrono::{DateTime, Utc};
use dapr::client::TonicClientWithAuth;
use futures::future::try_join_all;
use serde::{Deserialize, Serialize};

type Client = dapr::Client<TonicClientWithAuth>;

/// The argument of the actor method; `App\Actors\Reading` in PHP.
#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct Reading {
    celsius: f64,
    measured_at: DateTime<Utc>,
}

/// The result of the actor method; `App\Actors\Summary` in PHP.
#[derive(Debug, Deserialize)]
#[serde(rename_all = "camelCase")]
struct Summary {
    sensor: String,
    readings: u32,
    highest: Option<f64>,
    average: Option<f64>,
}

async fn report(
    mut client: Client,
    sensor: &str,
    celsius: f64,
) -> Result<Summary, dapr::error::Error> {
    let reading = Reading {
        celsius,
        measured_at: Utc::now(),
    };

    client
        .invoke_actor("Sensor", sensor, "report", reading, None)
        .await
}

#[tokio::main]
async fn main() -> Result<(), Box<dyn Error>> {
    let client = Client::new().await?; // finds its sidecar through the variables that `dapr run` sets
    let measured = [
        ("kitchen", vec![19.5, 20.5, 23.0]),
        ("cellar", vec![11.0, 12.0]),
    ];

    // All readings are sent at the same time. Dapr passes those of one sensor on one after the other.
    let reports = measured.iter().flat_map(|(sensor, temperatures)| {
        temperatures
            .iter()
            .map(|celsius| report(client.clone(), sensor, *celsius))
    });
    try_join_all(reports).await?;

    for (sensor, _) in measured {
        let summary: Summary = client
            .clone()
            .invoke_actor("Sensor", sensor, "summary", (), None)
            .await?;
        println!(
            "{}: {} readings, highest {:.1}, average {:.1}",
            summary.sensor,
            summary.readings,
            summary.highest.unwrap_or_default(),
            summary.average.unwrap_or_default(),
        );
    }

    Ok(())
}
