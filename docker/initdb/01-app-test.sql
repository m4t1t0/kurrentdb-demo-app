-- Runs once at first initialization of the postgres data volume: the test
-- environment's read model (doctrine.yaml when@test adds the _test suffix).
CREATE DATABASE app_test OWNER app;
