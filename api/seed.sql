-- ============================================================
-- SEED DATA UPDATE — jalankan di phpMyAdmin
-- Update URL foto sesuai nama file hash dari Vite build
-- ============================================================

SET NAMES utf8mb4;

UPDATE `buses` SET foto = '/image/armada/bus-59-seat.png'  WHERE id = 'bus-01';
UPDATE `buses` SET foto = '/image/armada/bus-59-seat.png'  WHERE id = 'bus-02';
UPDATE `buses` SET foto = '/image/armada/bus-31-seat.png'  WHERE id = 'bus-03';
UPDATE `buses` SET foto = '/image/armada/hiace-luxury.png' WHERE id = 'bus-04';
UPDATE `buses` SET foto = '/image/armada/bus-50-seat.jpg'  WHERE id = 'bus-05';
UPDATE `buses` SET foto = '/image/armada/elf-long.png'     WHERE id = 'bus-06';
UPDATE `buses` SET foto = '/image/armada/bus-35-seat.png'  WHERE id = 'bus-07';
UPDATE `buses` SET foto = '/image/armada/hiace-standart.png' WHERE id = 'bus-08';
