//! Attrappe für Tests und den lokalen Lauf: merkt sich das Ziel je Namen.

use super::{DnsProvider, RecordTarget};
use crate::error::ProviderError;
use async_trait::async_trait;
use std::collections::BTreeMap;
use std::sync::Mutex;

#[derive(Default)]
pub struct MockDns {
    records: Mutex<BTreeMap<String, RecordTarget>>,
    failure: Mutex<Option<ProviderError>>,
}

impl MockDns {
    pub fn new() -> Self {
        Self::default()
    }

    pub fn fail_with(&self, error: ProviderError) {
        *self.failure.lock().unwrap_or_else(|e| e.into_inner()) = Some(error);
    }

    pub fn heal(&self) {
        *self.failure.lock().unwrap_or_else(|e| e.into_inner()) = None;
    }

    pub fn target(&self, name: &str) -> Option<RecordTarget> {
        self.records
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .get(name)
            .cloned()
    }

    fn check(&self) -> Result<(), ProviderError> {
        match &*self.failure.lock().unwrap_or_else(|e| e.into_inner()) {
            Some(error) => Err(error.clone()),
            None => Ok(()),
        }
    }
}

#[async_trait]
impl DnsProvider for MockDns {
    async fn upsert(&self, name: &str, target: RecordTarget) -> Result<(), ProviderError> {
        self.check()?;
        self.records
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .insert(name.to_owned(), target);
        Ok(())
    }

    async fn delete(&self, name: &str) -> Result<(), ProviderError> {
        self.check()?;
        self.records
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .remove(name);
        Ok(())
    }
}
