-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Dec 04, 2026 at 12:39 PM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `kopsera`
--

-- --------------------------------------------------------

--
-- Table structure for table `audit_logs`
--

CREATE TABLE `audit_logs` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `actor_user_id` int(10) UNSIGNED NOT NULL,
  `entity_type` varchar(50) NOT NULL,
  `entity_id` bigint(20) UNSIGNED NOT NULL,
  `action` varchar(80) NOT NULL,
  `old_value_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`old_value_json`)),
  `new_value_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`new_value_json`)),
  `reason` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `buyers`
--

CREATE TABLE `buyers` (
  `id` int(10) UNSIGNED NOT NULL,
  `masked_code` varchar(40) NOT NULL COMMENT 'Kode anonim yang dilihat Primer, misal BUYER-HOREKA-01',
  `company_name` varchar(150) NOT NULL,
  `business_sector` varchar(100) NOT NULL,
  `npwp` varchar(35) NOT NULL,
  `nib` varchar(35) NOT NULL,
  `legal_doc_file` varchar(255) NOT NULL,
  `pic_name` varchar(120) NOT NULL,
  `pic_phone` varchar(30) NOT NULL,
  `finance_pic_name` varchar(120) NOT NULL,
  `finance_pic_phone` varchar(30) NOT NULL,
  `drop_address` text NOT NULL,
  `drop_coordinates` varchar(80) DEFAULT NULL,
  `logistics_notes` text DEFAULT NULL,
  `tier` enum('TIER_1_CBD_DP','TIER_2_TOP') NOT NULL DEFAULT 'TIER_1_CBD_DP',
  `min_dp_pct` decimal(5,2) NOT NULL DEFAULT 100.00,
  `credit_limit` decimal(15,2) NOT NULL DEFAULT 0.00,
  `current_exposure` decimal(15,2) NOT NULL DEFAULT 0.00,
  `top_days` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `verification_status` enum('PENDING_VERIFICATION','VERIFIED','SUSPENDED') NOT NULL DEFAULT 'PENDING_VERIFICATION',
  `verified_by` int(10) UNSIGNED DEFAULT NULL,
  `verified_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `commodity_price_logs`
--

CREATE TABLE `commodity_price_logs` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `product_id` int(10) UNSIGNED NOT NULL,
  `source_name` varchar(100) NOT NULL,
  `price` decimal(15,2) NOT NULL,
  `recorded_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `contracts`
--

CREATE TABLE `contracts` (
  `id` int(10) UNSIGNED NOT NULL,
  `contract_number` varchar(50) NOT NULL,
  `buyer_id` int(10) UNSIGNED NOT NULL,
  `sekunder_id` int(10) UNSIGNED NOT NULL,
  `product_id` int(10) UNSIGNED NOT NULL,
  `selected_grade` varchar(50) NOT NULL,
  `contract_type` enum('PUTUS','KONTRAK') NOT NULL,
  `pricing_scheme` enum('FIXED_LOCKED','INDEXED_COLLAR') NOT NULL DEFAULT 'FIXED_LOCKED',
  `total_qty` decimal(12,2) NOT NULL,
  `locked_buyer_unit_price` decimal(15,2) NOT NULL,
  `locked_primer_unit_price` decimal(15,2) NOT NULL,
  `operator_fee_pct` decimal(5,2) NOT NULL,
  `reserve_fund_pct` decimal(5,2) NOT NULL DEFAULT 1.00,
  `collar_min_price` decimal(15,2) DEFAULT NULL,
  `collar_max_price` decimal(15,2) DEFAULT NULL,
  `shrinkage_tolerance_pct` decimal(5,2) NOT NULL DEFAULT 2.00,
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `status` enum('DRAFT_RFQ','COUNTER_OFFER','PRICE_LOCKED','WAITING_DP','ACTIVE','COMPLETED','BREACHED','CANCELLED') NOT NULL DEFAULT 'DRAFT_RFQ',
  `locked_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `cooperatives`
--

CREATE TABLE `cooperatives` (
  `id` int(10) UNSIGNED NOT NULL,
  `coop_code` varchar(30) NOT NULL,
  `name` varchar(160) NOT NULL,
  `type` enum('SEKUNDER','PRIMER') NOT NULL,
  `member_count` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Jumlah anggota petani/peternak',
  `legal_doc_number` varchar(120) NOT NULL COMMENT 'Nomor AHU / Akta Notaris',
  `nib` varchar(30) NOT NULL COMMENT 'Nomor Induk Berusaha',
  `district` varchar(80) NOT NULL COMMENT 'Kecamatan',
  `regency` varchar(80) NOT NULL DEFAULT 'Kabupaten Garut',
  `address` text NOT NULL,
  `contact_phones` varchar(100) NOT NULL,
  `email` varchar(120) NOT NULL,
  `website` varchar(150) DEFAULT NULL,
  `social_media` varchar(150) DEFAULT NULL,
  `profile_narrative` text DEFAULT NULL,
  `bank_name` varchar(80) DEFAULT NULL,
  `bank_account_number` varchar(50) DEFAULT NULL,
  `bank_account_holder` varchar(150) DEFAULT NULL,
  `reliability_score` decimal(5,2) NOT NULL DEFAULT 100.00 COMMENT 'Skor performa 0-100',
  `verification_status` enum('PENDING','VERIFIED','SUSPENDED') NOT NULL DEFAULT 'PENDING',
  `verified_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `cooperatives`
--

INSERT INTO `cooperatives` (`id`, `coop_code`, `name`, `type`, `member_count`, `legal_doc_number`, `nib`, `district`, `regency`, `address`, `contact_phones`, `email`, `website`, `social_media`, `profile_narrative`, `bank_name`, `bank_account_number`, `bank_account_holder`, `reliability_score`, `verification_status`, `verified_at`, `created_at`) VALUES
(1, 'SEK-GRT-01', 'Koperasi Sekunder Rantai Pasok Kabupaten Garut (KOPSERA)', 'SEKUNDER', 5, 'AHU-0001001.AH.01.29.TAHUN 2026', '1411240000001', 'Tarogong Kidul', 'Kabupaten Garut', 'Jl. Pembangunan No. 1, Kec. Tarogong Kidul, Kabupaten Garut, Jawa Barat', '0262-231001', 'sekunder@kopseragarut.id', 'https://kopseragarut.id', '@kopseragarut', 'Pusat koordinasi rantai pasok komoditas pertanian, peternakan, dan produk olahan koperasi produsen se-Kabupaten Garut.', 'Bank BJB', '0098765432100', 'Koperasi Sekunder Rantai Pasok Kabupaten Garut', 100.00, 'VERIFIED', '2026-12-04 18:30:11', '2026-12-04 11:30:11'),
(2, 'PRM-GRT-01', 'Koperasi Putra Cisurupan Berdaya (KPCB)', 'PRIMER', 213, 'AHU-0000797.AH.01.29.TAHUN 2024', '1411240226472', 'Cisurupan', 'Kabupaten Garut', 'Kp. Jalan Cagak Ds. Karamatwangi Kec. Cisurupan Kab. Garut', '0852 2182 4124 / 0813 9493 4802', 'kop.pcb2024@gmail.com', NULL, NULL, 'Koperasi produsen hortikultura yang mengembangkan komoditas kentang sebagai produk unggulan daerah Cisurupan, Kabupaten Garut, serta produk olahan keripik kentang.', NULL, NULL, NULL, 100.00, 'VERIFIED', '2026-12-04 18:30:11', '2026-12-04 11:30:11'),
(3, 'PRM-GRT-02', 'Koperasi Produsen Sukaresmi Mulus Rahayu', 'PRIMER', 176, 'AHU-0004042.AH.01.39.Tahun 2024', '1312240051205', 'Sukaresmi', 'Kabupaten Garut', 'Kp. Cimenceuk RT 04 RW 06 Desa Mekarjaya Kec. Sukaresmi Kab. Garut Jawa Barat', '0831-6115-1987', 'mulusrahayusukaresmi@gmail.com', NULL, NULL, 'Koperasi produsen yang berfokus pada pengembangan agribisnis kentang konsumsi dan kentang industri terpadu serta pembibitan bersertifikat di Kecamatan Sukaresmi, Kabupaten Garut.', NULL, NULL, NULL, 100.00, 'VERIFIED', '2026-12-04 18:30:11', '2026-12-04 11:30:11'),
(4, 'PRM-GRT-03', 'Koperasi Produsen Multi Pihak Rasana Rasyidah Mandiri', 'PRIMER', 108, 'AHU-0002712.AH.01.38.TAHUN 2024 (Perubahan kedua)', '1235000422837', 'Sukaresmi', 'Kabupaten Garut', 'Kampung Buleud RT/RW 004/004 Desa Cintadamai Kecamatan Sukaresmi Kabupaten Garut Jawa Barat', '082119312425', 'Krrm354@gmail.com', NULL, NULL, 'Koperasi usaha penggemukan Domba Garut terintegrasi dan unit hilirisasi pangan siap santap kemasan pouch dan kaleng bermerek ODOGARR.', NULL, NULL, NULL, 100.00, 'VERIFIED', '2026-12-04 18:30:11', '2026-12-04 11:30:11'),
(5, 'PRM-GRT-04', 'Koperasi Produsen Peternak Cikal Maju', 'PRIMER', 140, 'AHU-0000801.AH.01.29 TAHUN 2024', '0309250174642', 'Pasirwangi', 'Kabupaten Garut', 'Kp. Babakan Falah RT 04 RW 01 Desa Karyamekar Kec. Pasirwangi Garut', '085294214265', 'Peternakcikalmaju@gmail.com', 'Peternakcikalmaju.id', 'Peternakdomba Garut Maju', 'Koperasi produsen peternakan komoditas Domba Garut (indukan/pejantan, bakalan, pedaging) serta pengolahan limbah ternak menjadi silase pakan dan pupuk kompos/hayati.', NULL, NULL, NULL, 100.00, 'VERIFIED', '2026-12-04 18:30:11', '2026-12-04 11:30:11'),
(6, 'PRM-GRT-05', 'Koperasi Horti Agro Makmur', 'PRIMER', 229, 'AHU-0000798.AH.01.29.Tahun 2024', '1212240035243', 'Pasirwangi', 'Kabupaten Garut', 'Kp. Cintsari RT 01 RW 02 Desa Padaawas Kecamatan Pasirwangi-Garut', '085223520066', 'hortiagromakmur@gmail.com', NULL, NULL, 'Koperasi wadah kolaborasi petani kentang sayur dan industri berkualitas premium di Pasirwangi Garut beserta produk olahan Drakent dan Potapia Food.', NULL, NULL, NULL, 100.00, 'VERIFIED', '2026-12-04 18:30:11', '2026-12-04 11:30:11');

-- --------------------------------------------------------

--
-- Table structure for table `demand_allocations`
--

CREATE TABLE `demand_allocations` (
  `id` int(10) UNSIGNED NOT NULL,
  `allocation_lot_code` varchar(60) NOT NULL,
  `ticket_id` int(10) UNSIGNED NOT NULL,
  `primer_id` int(10) UNSIGNED NOT NULL,
  `batch_id` int(10) UNSIGNED DEFAULT NULL,
  `supply_offer_id` int(10) UNSIGNED DEFAULT NULL,
  `parent_allocation_id` int(10) UNSIGNED DEFAULT NULL,
  `committed_qty` decimal(12,2) NOT NULL,
  `h2_checkin_status` enum('PENDING','CONFIRMED','DEFAULTED') NOT NULL DEFAULT 'PENDING',
  `h2_checkin_at` datetime DEFAULT NULL,
  `h2_proof_photo` varchar(255) DEFAULT NULL,
  `status` enum('LOCKED_BY_PRIMER','STANDBY_QUEUE','APPROVED_BY_SEKUNDER','VETOED','REASSIGNED','DISPATCHED','DELIVERED','DEFAULTED') NOT NULL DEFAULT 'LOCKED_BY_PRIMER',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ;

-- --------------------------------------------------------

--
-- Table structure for table `demand_tickets`
--

CREATE TABLE `demand_tickets` (
  `id` int(10) UNSIGNED NOT NULL,
  `ticket_code` varchar(50) NOT NULL,
  `contract_id` int(10) UNSIGNED NOT NULL,
  `termin_number` int(10) UNSIGNED NOT NULL DEFAULT 1,
  `delivery_date` date NOT NULL,
  `delivery_mode` enum('SEKUNDER_WAREHOUSE','DIRECT_DROP_WHITELABEL') NOT NULL DEFAULT 'SEKUNDER_WAREHOUSE',
  `total_qty` decimal(12,2) NOT NULL,
  `remaining_qty` decimal(12,2) NOT NULL,
  `primer_unit_price` decimal(15,2) NOT NULL,
  `status` enum('OPEN','PARTIALLY_ALLOCATED','FULLY_ALLOCATED','APPROVED_BY_SEKUNDER','IN_DELIVERY','QC_COMPLETED','SETTLED','CANCELLED') NOT NULL DEFAULT 'OPEN',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ;

-- --------------------------------------------------------

--
-- Table structure for table `invoices`
--

CREATE TABLE `invoices` (
  `id` int(10) UNSIGNED NOT NULL,
  `invoice_number` varchar(50) NOT NULL,
  `contract_id` int(10) UNSIGNED NOT NULL,
  `ticket_id` int(10) UNSIGNED DEFAULT NULL,
  `invoice_type` enum('DOWN_PAYMENT','FINAL_SETTLEMENT') NOT NULL,
  `gross_amount` decimal(15,2) NOT NULL,
  `due_date` date NOT NULL,
  `payment_status` enum('UNPAID','PARTIAL','PAID_VERIFIED','OVERDUE') NOT NULL DEFAULT 'UNPAID',
  `payment_proof` varchar(255) DEFAULT NULL,
  `verified_by` int(10) UNSIGNED DEFAULT NULL,
  `verified_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `primer_inventory_batches`
--

CREATE TABLE `primer_inventory_batches` (
  `id` int(10) UNSIGNED NOT NULL,
  `primer_id` int(10) UNSIGNED NOT NULL,
  `product_id` int(10) UNSIGNED NOT NULL,
  `batch_code` varchar(50) NOT NULL,
  `grade_label` varchar(50) NOT NULL,
  `source_member_name` varchar(150) NOT NULL COMMENT 'Nama petani/peternak anggota atau unit pengolahan',
  `hpp_unit_price` decimal(15,2) NOT NULL,
  `production_date` date NOT NULL,
  `expiry_date` date DEFAULT NULL,
  `available_qty` decimal(12,2) NOT NULL DEFAULT 0.00,
  `reserved_qty` decimal(12,2) NOT NULL DEFAULT 0.00,
  `dispatched_qty` decimal(12,2) NOT NULL DEFAULT 0.00,
  `status` enum('AVAILABLE','DEPLETED','EXPIRED') NOT NULL DEFAULT 'AVAILABLE',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ;

-- --------------------------------------------------------

--
-- Table structure for table `primer_product_capabilities`
--

CREATE TABLE `primer_product_capabilities` (
  `id` int(10) UNSIGNED NOT NULL,
  `primer_id` int(10) UNSIGNED NOT NULL,
  `product_id` int(10) UNSIGNED NOT NULL,
  `brand_name` varchar(120) DEFAULT NULL,
  `packaging_variants` varchar(255) DEFAULT NULL,
  `grade_available` varchar(150) NOT NULL,
  `permits_certifications` varchar(200) DEFAULT NULL COMMENT 'Halal, PIRT, BPOM, SKKH, SKLB, Benih Bersertifikat',
  `shelf_life_info` varchar(100) DEFAULT NULL,
  `supply_capacity_text` varchar(120) NOT NULL COMMENT 'Misal: 6 ton/hari, 50 ton/3 bulan, 100 kemasan/bulan',
  `monthly_capacity_numeric` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Estimasi kapasitas ekuivalen per bulan',
  `min_order_qty` decimal(12,2) NOT NULL DEFAULT 0.00,
  `min_order_note` varchar(200) DEFAULT NULL,
  `pricing_mode` enum('API_FOLLOW','FIXED_BASE','NEGOTIABLE_RANGE') NOT NULL DEFAULT 'FIXED_BASE',
  `base_price_min` decimal(15,2) DEFAULT NULL,
  `base_price_max` decimal(15,2) DEFAULT NULL,
  `delivery_reach` varchar(150) DEFAULT NULL,
  `payment_terms_note` varchar(200) DEFAULT NULL,
  `catalog_url` varchar(255) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `primer_product_capabilities`
--

INSERT INTO `primer_product_capabilities` (`id`, `primer_id`, `product_id`, `brand_name`, `packaging_variants`, `grade_available`, `permits_certifications`, `shelf_life_info`, `supply_capacity_text`, `monthly_capacity_numeric`, `min_order_qty`, `min_order_note`, `pricing_mode`, `base_price_min`, `base_price_max`, `delivery_reach`, `payment_terms_note`, `catalog_url`, `is_active`, `created_at`) VALUES
(1, 2, 1, 'Putra Cisurupan Berdaya', 'Karung Jaring Grosir', 'Grade A, B, C', '-', 'Segar', '6 ton / hari', 180000.00, 2000.00, '2 ton luar kota, 4-6 ton antar provinsi', 'API_FOLLOW', 10000.00, 12000.00, 'Luar kota dan antar provinsi', 'Cash', NULL, 1, '2026-12-04 11:30:11'),
(2, 2, 3, 'Putra Cisurupan Berdaya', 'Kemasan 250gr, 500gr, 1kg', 'Original', 'On Proses', '3 - 6 bulan', '200 kg / 14 hari', 400.00, 100.00, 'Minimum 100 kg', 'FIXED_BASE', 170000.00, 170000.00, 'Luar kota dan antar provinsi', 'Cash', NULL, 1, '2026-12-04 11:30:11'),
(3, 2, 4, 'Putra Cisurupan Berdaya', 'Kemasan 250gr, 500gr, 1kg', 'Original, Pedas Manis, Pedas Daun Jeruk', 'On Proses', '3 - 6 bulan', '200 kg / 14 hari', 400.00, 100.00, 'Minimum 100 kg', 'FIXED_BASE', 130000.00, 130000.00, 'Luar kota dan antar provinsi', 'Cash', NULL, 1, '2026-12-04 11:30:11'),
(4, 3, 1, 'Sukaresmi Mulus Rahayu', 'Karung / Grosir', 'AL, AB, ABC, DN, TO', 'Benih Bersertifikat Penangkar', 'Segar', '50 ton / 3 bulan', 16666.00, 0.00, 'Tidak ada batasan minimum pembelian', 'FIXED_BASE', 10000.00, 10000.00, 'Luar kota / antar provinsi', 'Cash atau Tempo sesuai perjanjian', NULL, 1, '2026-12-04 11:30:11'),
(5, 4, 2, 'Domba Garut Rasana', 'Ternak Hidup', 'Grade A (Domba Pedaging)', 'Non-sertifikasi pedaging', 'Ternak Hidup', '100 ekor / 3 bulan', 33.00, 30.00, 'Minimum 30 ekor bila diantar ke tempat', 'FIXED_BASE', 2297087.00, 2297087.00, 'Luar kota / antar provinsi', 'DP 50%, pelunasan setelah barang diterima', NULL, 1, '2026-12-04 11:30:11'),
(6, 4, 5, 'ODOGARR', 'Pouch 120g & Kaleng', 'Rendang, Tongseng, Gulai, Kari, Balado', 'Sterilisasi Retort', '2 Tahun', '100 kemasan / bulan', 100.00, 50.00, 'Minimum 50 kemasan', 'FIXED_BASE', 65000.00, 65000.00, 'Luar kota / antar provinsi', 'DP 50%, pelunasan setelah barang diterima', 'KATALOG ODOGARR.pdf', 1, '2026-12-04 11:30:11'),
(7, 5, 2, 'Domba Garut Cikal Maju', 'Ternak Hidup', 'Grade A (Indukan/Pejantan), Grade B (Bakalan), Grade C (Pedaging)', 'SKKH Dinas Peternakan, SKLB', 'Ternak Hidup', '90-100 ekor / 3 bulan (350-400 cempe/siklus)', 33.00, 20.00, '20 ekor Priangan Timur & Jabodetabek, 100 ekor antar provinsi', 'NEGOTIABLE_RANGE', 2500000.00, 4000000.00, 'Priangan Timur, Jabodetabek, dan antar provinsi', 'COD atau Transfer DP min. 30%, pelunasan setelah serah terima', NULL, 1, '2026-12-04 11:30:11'),
(8, 5, 8, 'Cikal Maju Silase', 'Plastik / Drum 30kg & 60kg', 'Silase Pakan Ternak', 'Dalam proses', '6 bulan - 2 tahun (kedap udara)', '5 ton / bulan', 5000.00, 100.00, '100 kg (minimal 3-4 drum)', 'NEGOTIABLE_RANGE', 1500.00, 2500.00, 'Priangan Timur, Jabodetabek, dan antar provinsi', 'COD atau Transfer DP min. 30%, pelunasan setelah serah terima', NULL, 1, '2026-12-04 11:30:11'),
(9, 5, 9, 'Teh Kohe / Cikal Maju Kompos', 'Karung 10kg/25kg & Jerigen Cair 5L', 'Pupuk Kompos Padat & Cair', 'Dalam proses', '12 - 24 bulan', '3 ton / bulan', 3000.00, 250.00, '10 karung (250 kg)', 'NEGOTIABLE_RANGE', 1000.00, 2000.00, 'Priangan Timur, Jabodetabek, dan antar provinsi', 'COD atau Transfer DP min. 30%, pelunasan setelah serah terima', NULL, 1, '2026-12-04 11:30:11'),
(10, 6, 1, 'Horty Agro', 'Karung / Keranjang', 'AL, AB, ABC, DN (Bibit), TO (Ares)', 'Benih/bibit bersertifikat penangkar', 'Segar', '50 ton / bulan', 50000.00, 10.00, 'Minimum 10 kg', 'FIXED_BASE', 10000.00, 10000.00, 'Luar kota / antar provinsi', 'Cash, atau tempo maksimal 1 bulan', NULL, 1, '2026-12-04 11:30:11'),
(11, 6, 6, 'Drakent (Darajat Kentang)', 'Kemasan Pouch / Bungkus', 'Keripik Kentang & French Fries', 'Halal, PIRT, BPOM', '6 bulan', '100 dozen / bulan', 1200.00, 10.00, 'Minimum 10 bungkus', 'FIXED_BASE', 100000.00, 100000.00, 'Luar kota / antar provinsi', 'Cash', 'https://linktr.ee/agrojayamakmur79', 1, '2026-12-04 11:30:11'),
(12, 6, 7, 'Potapia food', 'Kemasan Frozen 500gr', 'Original (Kentang Dadu)', 'Halal, PIRT, BPOM', '6 bulan di freezer', '1000 dozen / bulan', 12000.00, 1.00, 'Minimum 1 bungkus', 'FIXED_BASE', 10000.00, 10000.00, 'Luar kota / antar provinsi', 'Cash', NULL, 1, '2026-12-04 11:30:11');

-- --------------------------------------------------------

--
-- Table structure for table `products_catalog`
--

CREATE TABLE `products_catalog` (
  `id` int(10) UNSIGNED NOT NULL,
  `sku` varchar(40) NOT NULL,
  `name` varchar(150) NOT NULL,
  `category_type` enum('RAW_COMMODITY','PROCESSED_GOOD') NOT NULL,
  `unit` varchar(30) NOT NULL COMMENT 'kg, ekor, kemasan',
  `grade_options` varchar(200) NOT NULL COMMENT 'Daftar pilihan grade, misal AL, AB, ABC, DN, TO',
  `external_api_code` varchar(60) DEFAULT NULL COMMENT 'Kode referensi API Komoditas (NULL untuk olahan)',
  `last_api_price` decimal(15,2) DEFAULT NULL,
  `last_api_updated_at` datetime DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `products_catalog`
--

INSERT INTO `products_catalog` (`id`, `sku`, `name`, `category_type`, `unit`, `grade_options`, `external_api_code`, `last_api_price`, `last_api_updated_at`, `is_active`, `created_at`) VALUES
(1, 'RAW-KNT-01', 'Kentang Segar Konsumsi & Industri Garut', 'RAW_COMMODITY', 'kg', 'AL, AB, ABC, A, B, C, DN (Bibit), TO (Ares)', 'COM-POTATO-ID', 10000.00, '2026-12-04 18:30:11', 1, '2026-12-04 11:30:11'),
(2, 'RAW-DMB-01', 'Domba Garut Hidup (Pedaging, Bakalan, Indukan)', 'RAW_COMMODITY', 'ekor', 'Grade A (Indukan/Pejantan), Grade B (Bakalan), Grade C (Pedaging)', 'COM-SHEEP-ID', 2350000.00, '2026-12-04 18:30:11', 1, '2026-12-04 11:30:11'),
(3, 'PRC-KRP-01', 'Keripik Kentang Original (Putra Cisurupan)', 'PROCESSED_GOOD', 'kg', 'Kemasan 250gr, 500gr, 1kg', NULL, NULL, NULL, 1, '2026-12-04 11:30:11'),
(4, 'PRC-KRP-02', 'Keripik Kentang Mustofa (Original, Pedas Manis, Daun Jeruk)', 'PROCESSED_GOOD', 'kg', 'Kemasan 250gr, 500gr, 1kg', NULL, NULL, NULL, 1, '2026-12-04 11:30:11'),
(5, 'PRC-ODG-01', 'ODOGARR Olahan Domba Garut Siap Santap (Pouch & Kaleng)', 'PROCESSED_GOOD', 'kemasan', 'Rendang, Tongseng, Gulai, Kari, Balado', NULL, NULL, NULL, 1, '2026-12-04 11:30:11'),
(6, 'PRC-DRK-01', 'Keripik Kentang & French Fries Drakent', 'PROCESSED_GOOD', 'kg', 'Varian Rasa & Ukuran', NULL, NULL, NULL, 1, '2026-12-04 11:30:11'),
(7, 'PRC-PTV-01', 'Kentang Dadu Frozen Potapia Food', 'PROCESSED_GOOD', 'kg', 'Original (500gr/kemasan)', NULL, NULL, NULL, 1, '2026-12-04 11:30:11'),
(8, 'PRC-SLS-01', 'Silase Pakan Ternak Fermentasi', 'PROCESSED_GOOD', 'kg', 'Kemasan Plastik / Drum 30kg & 60kg', NULL, NULL, NULL, 1, '2026-12-04 11:30:11'),
(9, 'PRC-PPK-01', 'Pupuk Kompos Padat & Pupuk Organik Cair (Teh Kohe)', 'PROCESSED_GOOD', 'kg', 'Karung Padat 10kg/25kg & Cair 5 Liter', NULL, NULL, NULL, 1, '2026-12-04 11:30:11');

-- --------------------------------------------------------

--
-- Table structure for table `qc_bast_records`
--

CREATE TABLE `qc_bast_records` (
  `id` int(10) UNSIGNED NOT NULL,
  `allocation_id` int(10) UNSIGNED NOT NULL,
  `stage` enum('SEKUNDER_GATE_IN','BUYER_FINAL_BAST') NOT NULL,
  `sent_qty` decimal(12,2) NOT NULL,
  `accepted_net_qty` decimal(12,2) NOT NULL,
  `natural_shrinkage_qty` decimal(12,2) NOT NULL DEFAULT 0.00,
  `rejected_qty` decimal(12,2) NOT NULL DEFAULT 0.00,
  `bast_doc_number` varchar(60) NOT NULL,
  `proof_photo` varchar(255) NOT NULL,
  `verified_by` int(10) UNSIGNED NOT NULL,
  `verified_at` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `settlement_ledgers`
--

CREATE TABLE `settlement_ledgers` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `ledger_code` varchar(50) NOT NULL,
  `invoice_id` int(10) UNSIGNED NOT NULL,
  `allocation_id` int(10) UNSIGNED DEFAULT NULL,
  `recipient_type` enum('SEKUNDER_FEE','KOPERASI_RESERVE','PRIMER_NET') NOT NULL,
  `cooperative_id` int(10) UNSIGNED NOT NULL,
  `net_amount` decimal(15,2) NOT NULL,
  `disbursement_status` enum('PENDING_BANK_DATA','PENDING_TRANSFER','TRANSFERRED') NOT NULL DEFAULT 'PENDING_BANK_DATA',
  `transfer_ref` varchar(100) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `supply_push_offers`
--

CREATE TABLE `supply_push_offers` (
  `id` int(10) UNSIGNED NOT NULL,
  `offer_code` varchar(40) NOT NULL,
  `primer_id` int(10) UNSIGNED NOT NULL,
  `batch_id` int(10) UNSIGNED NOT NULL,
  `product_id` int(10) UNSIGNED NOT NULL,
  `grade_label` varchar(50) NOT NULL,
  `offered_qty` decimal(12,2) NOT NULL,
  `remaining_qty` decimal(12,2) NOT NULL,
  `asking_unit_price` decimal(15,2) NOT NULL,
  `ready_date` date NOT NULL,
  `notes` text DEFAULT NULL,
  `status` enum('SUBMITTED','VERIFIED_OPEN','PARTIALLY_ASSIGNED','FULLY_ASSIGNED','CANCELLED') NOT NULL DEFAULT 'SUBMITTED',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ;

-- --------------------------------------------------------

--
-- Table structure for table `ticket_discussions`
--

CREATE TABLE `ticket_discussions` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `ticket_id` int(10) UNSIGNED NOT NULL,
  `sender_user_id` int(10) UNSIGNED NOT NULL,
  `sender_coop_id` int(10) UNSIGNED NOT NULL,
  `message` text NOT NULL,
  `is_retracted` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int(10) UNSIGNED NOT NULL,
  `cooperative_id` int(10) UNSIGNED DEFAULT NULL,
  `buyer_id` int(10) UNSIGNED DEFAULT NULL,
  `role` enum('SEKUNDER_ADMIN','PRIMER_ADMIN','BUYER_PIC') NOT NULL,
  `full_name` varchar(120) NOT NULL,
  `email` varchar(120) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `phone` varchar(60) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`id`, `cooperative_id`, `buyer_id`, `role`, `full_name`, `email`, `password_hash`, `phone`, `is_active`, `created_at`) VALUES
(1, 1, NULL, 'SEKUNDER_ADMIN', 'Operator Pusat Kopsera Garut', 'sekunder@kopseragarut.id', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', '0262-231001', 1, '2026-12-04 11:30:11'),
(2, 2, NULL, 'PRIMER_ADMIN', 'Admin Putra Cisurupan Berdaya', 'kop.pcb2024@gmail.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', '0852 2182 4124', 1, '2026-12-04 11:30:11'),
(3, 3, NULL, 'PRIMER_ADMIN', 'Admin Sukaresmi Mulus Rahayu', 'mulusrahayusukaresmi@gmail.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', '0831-6115-1987', 1, '2026-12-04 11:30:11'),
(4, 4, NULL, 'PRIMER_ADMIN', 'Admin KMP Rasana Rasyidah Mandiri', 'Krrm354@gmail.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', '082119312425', 1, '2026-12-04 11:30:11'),
(5, 5, NULL, 'PRIMER_ADMIN', 'Admin Peternak Cikal Maju', 'Peternakcikalmaju@gmail.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', '085294214265', 1, '2026-12-04 11:30:11'),
(6, 6, NULL, 'PRIMER_ADMIN', 'Admin Horti Agro Makmur', 'hortiagromakmur@gmail.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', '085223520066', 1, '2026-12-04 11:30:11');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `audit_logs`
--
ALTER TABLE `audit_logs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_audit_entity` (`entity_type`,`entity_id`),
  ADD KEY `fk_audit_actor` (`actor_user_id`);

--
-- Indexes for table `buyers`
--
ALTER TABLE `buyers`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uk_buyer_masked_code` (`masked_code`),
  ADD UNIQUE KEY `uk_buyer_npwp` (`npwp`),
  ADD KEY `idx_buyer_status` (`verification_status`);

--
-- Indexes for table `commodity_price_logs`
--
ALTER TABLE `commodity_price_logs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_price_product_time` (`product_id`,`recorded_at`);

--
-- Indexes for table `contracts`
--
ALTER TABLE `contracts`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uk_contract_number` (`contract_number`),
  ADD KEY `fk_contract_buyer` (`buyer_id`),
  ADD KEY `fk_contract_sekunder` (`sekunder_id`),
  ADD KEY `fk_contract_product` (`product_id`);

--
-- Indexes for table `cooperatives`
--
ALTER TABLE `cooperatives`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uk_coop_code` (`coop_code`),
  ADD UNIQUE KEY `uk_coop_nib` (`nib`),
  ADD KEY `idx_coop_type_status` (`type`,`verification_status`);

--
-- Indexes for table `demand_allocations`
--
ALTER TABLE `demand_allocations`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uk_allocation_lot` (`allocation_lot_code`),
  ADD KEY `fk_alloc_ticket` (`ticket_id`),
  ADD KEY `fk_alloc_primer` (`primer_id`),
  ADD KEY `fk_alloc_batch` (`batch_id`),
  ADD KEY `fk_alloc_offer` (`supply_offer_id`),
  ADD KEY `fk_alloc_parent` (`parent_allocation_id`);

--
-- Indexes for table `demand_tickets`
--
ALTER TABLE `demand_tickets`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uk_ticket_code` (`ticket_code`),
  ADD KEY `fk_ticket_contract` (`contract_id`);

--
-- Indexes for table `invoices`
--
ALTER TABLE `invoices`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uk_invoice_number` (`invoice_number`),
  ADD KEY `fk_inv_contract` (`contract_id`),
  ADD KEY `fk_inv_ticket` (`ticket_id`);

--
-- Indexes for table `primer_inventory_batches`
--
ALTER TABLE `primer_inventory_batches`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uk_primer_batch` (`batch_code`),
  ADD KEY `fk_batch_primer` (`primer_id`),
  ADD KEY `fk_batch_product` (`product_id`);

--
-- Indexes for table `primer_product_capabilities`
--
ALTER TABLE `primer_product_capabilities`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_cap_primer_prod` (`primer_id`,`product_id`),
  ADD KEY `fk_cap_product` (`product_id`);

--
-- Indexes for table `products_catalog`
--
ALTER TABLE `products_catalog`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uk_product_sku` (`sku`);

--
-- Indexes for table `qc_bast_records`
--
ALTER TABLE `qc_bast_records`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uk_bast_doc` (`bast_doc_number`),
  ADD KEY `fk_qc_alloc` (`allocation_id`),
  ADD KEY `fk_qc_verifier` (`verified_by`);

--
-- Indexes for table `settlement_ledgers`
--
ALTER TABLE `settlement_ledgers`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uk_ledger_code` (`ledger_code`),
  ADD KEY `fk_ledger_invoice` (`invoice_id`),
  ADD KEY `fk_ledger_alloc` (`allocation_id`),
  ADD KEY `fk_ledger_coop` (`cooperative_id`);

--
-- Indexes for table `supply_push_offers`
--
ALTER TABLE `supply_push_offers`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uk_offer_code` (`offer_code`),
  ADD KEY `fk_offer_primer` (`primer_id`),
  ADD KEY `fk_offer_batch` (`batch_id`),
  ADD KEY `fk_offer_product` (`product_id`);

--
-- Indexes for table `ticket_discussions`
--
ALTER TABLE `ticket_discussions`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_disc_ticket` (`ticket_id`,`created_at`),
  ADD KEY `fk_disc_user` (`sender_user_id`),
  ADD KEY `fk_disc_coop` (`sender_coop_id`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uk_user_email` (`email`),
  ADD KEY `fk_user_coop` (`cooperative_id`),
  ADD KEY `fk_user_buyer` (`buyer_id`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `audit_logs`
--
ALTER TABLE `audit_logs`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `buyers`
--
ALTER TABLE `buyers`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `commodity_price_logs`
--
ALTER TABLE `commodity_price_logs`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `contracts`
--
ALTER TABLE `contracts`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `cooperatives`
--
ALTER TABLE `cooperatives`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `demand_allocations`
--
ALTER TABLE `demand_allocations`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `demand_tickets`
--
ALTER TABLE `demand_tickets`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `invoices`
--
ALTER TABLE `invoices`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `primer_inventory_batches`
--
ALTER TABLE `primer_inventory_batches`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `primer_product_capabilities`
--
ALTER TABLE `primer_product_capabilities`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=13;

--
-- AUTO_INCREMENT for table `products_catalog`
--
ALTER TABLE `products_catalog`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=10;

--
-- AUTO_INCREMENT for table `qc_bast_records`
--
ALTER TABLE `qc_bast_records`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `settlement_ledgers`
--
ALTER TABLE `settlement_ledgers`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `supply_push_offers`
--
ALTER TABLE `supply_push_offers`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `ticket_discussions`
--
ALTER TABLE `ticket_discussions`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `audit_logs`
--
ALTER TABLE `audit_logs`
  ADD CONSTRAINT `fk_audit_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`);

--
-- Constraints for table `commodity_price_logs`
--
ALTER TABLE `commodity_price_logs`
  ADD CONSTRAINT `fk_price_product` FOREIGN KEY (`product_id`) REFERENCES `products_catalog` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `contracts`
--
ALTER TABLE `contracts`
  ADD CONSTRAINT `fk_contract_buyer` FOREIGN KEY (`buyer_id`) REFERENCES `buyers` (`id`),
  ADD CONSTRAINT `fk_contract_product` FOREIGN KEY (`product_id`) REFERENCES `products_catalog` (`id`),
  ADD CONSTRAINT `fk_contract_sekunder` FOREIGN KEY (`sekunder_id`) REFERENCES `cooperatives` (`id`);

--
-- Constraints for table `demand_allocations`
--
ALTER TABLE `demand_allocations`
  ADD CONSTRAINT `fk_alloc_batch` FOREIGN KEY (`batch_id`) REFERENCES `primer_inventory_batches` (`id`),
  ADD CONSTRAINT `fk_alloc_offer` FOREIGN KEY (`supply_offer_id`) REFERENCES `supply_push_offers` (`id`),
  ADD CONSTRAINT `fk_alloc_parent` FOREIGN KEY (`parent_allocation_id`) REFERENCES `demand_allocations` (`id`),
  ADD CONSTRAINT `fk_alloc_primer` FOREIGN KEY (`primer_id`) REFERENCES `cooperatives` (`id`),
  ADD CONSTRAINT `fk_alloc_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `demand_tickets` (`id`);

--
-- Constraints for table `demand_tickets`
--
ALTER TABLE `demand_tickets`
  ADD CONSTRAINT `fk_ticket_contract` FOREIGN KEY (`contract_id`) REFERENCES `contracts` (`id`);

--
-- Constraints for table `invoices`
--
ALTER TABLE `invoices`
  ADD CONSTRAINT `fk_inv_contract` FOREIGN KEY (`contract_id`) REFERENCES `contracts` (`id`),
  ADD CONSTRAINT `fk_inv_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `demand_tickets` (`id`);

--
-- Constraints for table `primer_inventory_batches`
--
ALTER TABLE `primer_inventory_batches`
  ADD CONSTRAINT `fk_batch_primer` FOREIGN KEY (`primer_id`) REFERENCES `cooperatives` (`id`),
  ADD CONSTRAINT `fk_batch_product` FOREIGN KEY (`product_id`) REFERENCES `products_catalog` (`id`);

--
-- Constraints for table `primer_product_capabilities`
--
ALTER TABLE `primer_product_capabilities`
  ADD CONSTRAINT `fk_cap_primer` FOREIGN KEY (`primer_id`) REFERENCES `cooperatives` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_cap_product` FOREIGN KEY (`product_id`) REFERENCES `products_catalog` (`id`);

--
-- Constraints for table `qc_bast_records`
--
ALTER TABLE `qc_bast_records`
  ADD CONSTRAINT `fk_qc_alloc` FOREIGN KEY (`allocation_id`) REFERENCES `demand_allocations` (`id`),
  ADD CONSTRAINT `fk_qc_verifier` FOREIGN KEY (`verified_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `settlement_ledgers`
--
ALTER TABLE `settlement_ledgers`
  ADD CONSTRAINT `fk_ledger_alloc` FOREIGN KEY (`allocation_id`) REFERENCES `demand_allocations` (`id`),
  ADD CONSTRAINT `fk_ledger_coop` FOREIGN KEY (`cooperative_id`) REFERENCES `cooperatives` (`id`),
  ADD CONSTRAINT `fk_ledger_invoice` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`);

--
-- Constraints for table `supply_push_offers`
--
ALTER TABLE `supply_push_offers`
  ADD CONSTRAINT `fk_offer_batch` FOREIGN KEY (`batch_id`) REFERENCES `primer_inventory_batches` (`id`),
  ADD CONSTRAINT `fk_offer_primer` FOREIGN KEY (`primer_id`) REFERENCES `cooperatives` (`id`),
  ADD CONSTRAINT `fk_offer_product` FOREIGN KEY (`product_id`) REFERENCES `products_catalog` (`id`);

--
-- Constraints for table `ticket_discussions`
--
ALTER TABLE `ticket_discussions`
  ADD CONSTRAINT `fk_disc_coop` FOREIGN KEY (`sender_coop_id`) REFERENCES `cooperatives` (`id`),
  ADD CONSTRAINT `fk_disc_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `demand_tickets` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_disc_user` FOREIGN KEY (`sender_user_id`) REFERENCES `users` (`id`);

--
-- Constraints for table `users`
--
ALTER TABLE `users`
  ADD CONSTRAINT `fk_user_buyer` FOREIGN KEY (`buyer_id`) REFERENCES `buyers` (`id`),
  ADD CONSTRAINT `fk_user_coop` FOREIGN KEY (`cooperative_id`) REFERENCES `cooperatives` (`id`);
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
